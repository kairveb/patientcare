<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('transport_requests')) {
            return;
        }

        Schema::table('transport_requests', function (Blueprint $table): void {
            if (! Schema::hasColumn('transport_requests', 'cancellation_status')) {
                $table->string('cancellation_status', 20)->nullable();
            }
            if (! Schema::hasColumn('transport_requests', 'cancellation_requested_at')) {
                $table->timestamp('cancellation_requested_at')->nullable();
            }
            if (! Schema::hasColumn('transport_requests', 'cancellation_status_updated_at')) {
                $table->timestamp('cancellation_status_updated_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('transport_requests')) {
            return;
        }

        Schema::table('transport_requests', function (Blueprint $table): void {
            $columns = array_values(array_filter(
                ['cancellation_status', 'cancellation_requested_at', 'cancellation_status_updated_at'],
                fn (string $column): bool => Schema::hasColumn('transport_requests', $column)
            ));

            if ($columns !== []) {
                $table->dropColumn($columns);
            }
        });
    }
};
