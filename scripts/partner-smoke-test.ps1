<#
.SYNOPSIS
Checks the PatientCare partner status endpoint and exercises one signed webhook twice.

.DESCRIPTION
Run only against a non-production PatientCare environment with a disposable,
pre-mapped test reference. The second POST reuses the same event ID and body.
This script never prints the API key or webhook secret and blocks the known
production hostname.

.EXAMPLE
.\scripts\partner-smoke-test.ps1 `
  -BaseUrl 'https://patientcare-test.example.invalid' `
  -PartnerCode bdms `
  -ApiKey '<test key supplied privately>' `
  -WebhookSecret '<test secret supplied privately>' `
  -WebhookBodyJson '{"event_id":"qa-bdms-001","external_id":"test-bill-external-id","status":"RECEIVED"}'

.EXAMPLE
.\scripts\partner-smoke-test.ps1 `
  -BaseUrl 'https://patientcare-test.example.invalid' `
  -PartnerCode hrms `
  -ProviderRef 'test-provider-ref' `
  -ApiKey '<test key supplied privately>' `
  -WebhookSecret '<test secret supplied privately>' `
  -WebhookBodyJson '{"event_id":"qa-hrms-001","provider_ref":"test-provider-ref","version":1,"schedule":[],"unavailable":[]}'
#>

[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)]
    [string] $BaseUrl,

    [Parameter(Mandatory = $true)]
    [ValidateSet('bdms', 'hics', 'lis', 'ris', 'pms', 'emrs', 'hrms', 'hads', 'sas', 'vrds')]
    [string] $PartnerCode,

    [Parameter(Mandatory = $true)]
    [string] $ApiKey,

    [Parameter(Mandatory = $true)]
    [string] $WebhookSecret,

    [Parameter(Mandatory = $true)]
    [string] $WebhookBodyJson,

    [string] $ProviderRef
)

$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Net.Http
$normalizedCode = $PartnerCode.ToLowerInvariant()
$baseUri = $null
if (-not [Uri]::TryCreate($BaseUrl, [UriKind]::Absolute, [ref] $baseUri)) {
    throw 'BaseUrl must be an absolute HTTPS URL.'
}
if ($baseUri.Scheme -ne 'https' -and
    -not ($baseUri.IsLoopback -and $baseUri.Scheme -eq 'http')) {
    throw 'Use HTTPS, except for an HTTP loopback development server.'
}
if ($baseUri.Host.TrimEnd('.') -ieq 'patientaccess.djnrmhs.com') {
    throw 'Production is blocked. Use an approved non-production environment.'
}
if (-not [string]::IsNullOrEmpty($baseUri.UserInfo)) {
    throw 'Do not put credentials in the BaseUrl.'
}
if ($baseUri.AbsolutePath.TrimEnd('/') -ne '' -or $baseUri.Query -or $baseUri.Fragment) {
    throw 'BaseUrl must be the environment origin without a path, query, or fragment.'
}
if ([string]::IsNullOrWhiteSpace($ApiKey) -or [string]::IsNullOrWhiteSpace($WebhookSecret)) {
    throw 'ApiKey and WebhookSecret must be provided privately at invocation time.'
}

$bodyObject = ConvertFrom-Json -InputObject $WebhookBodyJson -ErrorAction Stop
$eventId = [string] $bodyObject.event_id
if ([string]::IsNullOrWhiteSpace($eventId) -or $eventId.Length -gt 191) {
    throw 'WebhookBodyJson must contain an event_id no longer than 191 characters.'
}
if ($normalizedCode -eq 'hrms') {
    if ([string]::IsNullOrWhiteSpace($ProviderRef)) {
        throw 'ProviderRef is required for the HRMS availability route.'
    }
    if ([string] $bodyObject.provider_ref -ne $ProviderRef) {
        throw 'ProviderRef must match provider_ref in WebhookBodyJson.'
    }
}

$webhookPaths = @{
    bdms = '/api/v1/integrations/bdms/webhooks/payment-status'
    hics = '/api/v1/integrations/hics/webhooks/loa-status'
    lis  = '/api/v1/integrations/lis/webhooks/results'
    ris  = '/api/v1/integrations/ris/webhooks/results'
    pms  = '/api/v1/integrations/pms/webhooks/dispense-status'
    emrs = '/api/v1/integrations/emrs/webhooks/clinical-document'
    hads = '/api/v1/integrations/hads/webhooks/export-status'
    sas  = '/api/v1/integrations/sas/webhooks/account-status'
    vrds = '/api/v1/integrations/vrds/webhooks/dispatch-status'
}
if ($normalizedCode -eq 'hrms') {
    $escapedProviderRef = [Uri]::EscapeDataString($ProviderRef)
    $webhookPath = "/api/v1/integrations/hrms/providers/$escapedProviderRef/availability"
} else {
    $webhookPath = $webhookPaths[$normalizedCode]
}

function Invoke-JsonCall {
    param(
        [Parameter(Mandatory = $true)]
        [System.Net.Http.HttpClient] $Client,
        [Parameter(Mandatory = $true)]
        [System.Net.Http.HttpMethod] $Method,
        [Parameter(Mandatory = $true)]
        [Uri] $Uri,
        [Parameter(Mandatory = $true)]
        [hashtable] $Headers,
        [byte[]] $BodyBytes
    )

    $message = [System.Net.Http.HttpRequestMessage]::new($Method, $Uri)
    foreach ($name in $Headers.Keys) {
        if (-not $message.Headers.TryAddWithoutValidation($name, [string] $Headers[$name])) {
            $message.Dispose()
            throw "Could not set required HTTP header [$name]."
        }
    }
    if ($null -ne $BodyBytes) {
        $message.Content = [System.Net.Http.ByteArrayContent]::new($BodyBytes)
        $message.Content.Headers.ContentType =
            [System.Net.Http.Headers.MediaTypeHeaderValue]::Parse('application/json; charset=utf-8')
    }

    try {
        $response = $Client.SendAsync($message).GetAwaiter().GetResult()
        $responseText = $response.Content.ReadAsStringAsync().GetAwaiter().GetResult()
        $responseBody = $null
        if (-not [string]::IsNullOrWhiteSpace($responseText)) {
            $responseBody = ConvertFrom-Json -InputObject $responseText -ErrorAction Stop
        }

        return [pscustomobject] @{
            StatusCode = [int] $response.StatusCode
            Body       = $responseBody
        }
    } finally {
        if ($null -ne $response) {
            $response.Dispose()
        }
        $message.Dispose()
    }
}

$handler = [System.Net.Http.HttpClientHandler]::new()
$handler.AllowAutoRedirect = $false
$client = [System.Net.Http.HttpClient]::new($handler)
try {
    $authHeaders = @{
        'X-Partner-Code'    = $normalizedCode
        'X-Integration-Key'  = $ApiKey
        'Accept'            = 'application/json'
    }
    $statusUri = [Uri]::new($baseUri, '/api/v1/integrations/partner/status')
    Write-Host "Checking partner status for $normalizedCode..."
    $ping = Invoke-JsonCall -Client $client -Method ([System.Net.Http.HttpMethod]::Get) `
        -Uri $statusUri -Headers $authHeaders
    if ($ping.StatusCode -lt 200 -or $ping.StatusCode -ge 300 -or -not $ping.Body.success) {
        throw "Partner status ping failed with HTTP $($ping.StatusCode): $($ping.Body | ConvertTo-Json -Compress -Depth 10)"
    }
    Write-Host "Status ping: HTTP $($ping.StatusCode) $($ping.Body | ConvertTo-Json -Compress -Depth 10)"

    $timestamp = [string] [DateTimeOffset]::UtcNow.ToUnixTimeSeconds()
    $signedMessage = $timestamp + '.' + $WebhookBodyJson
    $hmac = [System.Security.Cryptography.HMACSHA256]::new(
        [System.Text.Encoding]::UTF8.GetBytes($WebhookSecret)
    )
    try {
        $signatureBytes = $hmac.ComputeHash([System.Text.Encoding]::UTF8.GetBytes($signedMessage))
    } finally {
        $hmac.Dispose()
    }
    $signature = [BitConverter]::ToString($signatureBytes).Replace('-', '').ToLowerInvariant()
    $webhookHeaders = @{
        'X-Partner-Code'       = $normalizedCode
        'X-Integration-Key'     = $ApiKey
        'X-Webhook-Timestamp'   = $timestamp
        'X-Webhook-Signature'   = $signature
        'X-Event-Id'            = $eventId
        'Accept'                = 'application/json'
    }
    $bodyBytes = [System.Text.Encoding]::UTF8.GetBytes($WebhookBodyJson)
    $webhookUri = [Uri]::new($baseUri, $webhookPath)

    Write-Host "Sending signed test event [$eventId] to $webhookPath..."
    $first = Invoke-JsonCall -Client $client -Method ([System.Net.Http.HttpMethod]::Post) `
        -Uri $webhookUri -Headers $webhookHeaders -BodyBytes $bodyBytes
    Write-Host "First response: HTTP $($first.StatusCode) $($first.Body | ConvertTo-Json -Compress -Depth 10)"

    Write-Host 'Re-sending the identical event ID and request body...'
    $duplicate = Invoke-JsonCall -Client $client -Method ([System.Net.Http.HttpMethod]::Post) `
        -Uri $webhookUri -Headers $webhookHeaders -BodyBytes $bodyBytes
    Write-Host "Duplicate response: HTTP $($duplicate.StatusCode) $($duplicate.Body | ConvertTo-Json -Compress -Depth 10)"

    $firstComparable = $first.Body | Select-Object * -ExcludeProperty request_id
    $duplicateComparable = $duplicate.Body | Select-Object * -ExcludeProperty request_id
    $firstJson = ConvertTo-Json -InputObject $firstComparable -Compress -Depth 10
    $duplicateJson = ConvertTo-Json -InputObject $duplicateComparable -Compress -Depth 10
    if ($first.StatusCode -ne $duplicate.StatusCode -or $firstJson -ne $duplicateJson) {
        throw 'The duplicate event did not return the same stored status/body (excluding per-request request_id).'
    }
    Write-Host 'Idempotency check passed: duplicate returned the same status and business response.'
} finally {
    $client.Dispose()
    $handler.Dispose()
}
