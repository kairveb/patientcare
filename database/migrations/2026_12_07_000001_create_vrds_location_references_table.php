<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vrds_location_references')) {
            Schema::create('vrds_location_references', function (Blueprint $table): void {
                $table->id();
                $table->string('type', 12);
                $table->string('local_zone', 40)->nullable()->unique();
                $table->string('facility_code', 64)->nullable();
                $fleetRef = $table->string('fleet_ref', 64);
                if (DB::connection()->getDriverName() === 'mysql') {
                    $fleetRef->collation('utf8mb4_bin');
                }
                $fleetRef->unique();
                $table->string('label', 191);
                $table->boolean('active')->default(true);
                $table->boolean('approved')->default(false);
                $table->timestamps();
            });
        }

        if (Schema::hasTable('transport_requests')
            && ! Schema::hasColumn('transport_requests', 'external_location_ref_id')) {
            Schema::table('transport_requests', function (Blueprint $table): void {
                $table->foreignId('external_location_ref_id')
                    ->nullable()
                    ->constrained('vrds_location_references')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('transport_requests')
            && Schema::hasColumn('transport_requests', 'external_location_ref_id')) {
            Schema::table('transport_requests', function (Blueprint $table): void {
                $table->dropConstrainedForeignId('external_location_ref_id');
            });
        }

        Schema::dropIfExists('vrds_location_references');
    }
};
