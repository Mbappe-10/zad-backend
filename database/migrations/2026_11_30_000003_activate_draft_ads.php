<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The ads form used to save every new ad as a draft, which the app hides.
 * Ads added that way were meant to be live, so they become active once.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('platform_records')
            ->where('resource', 'ads')
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get(['id', 'status', 'payload'])
            ->each(function (object $row): void {
                $payload = json_decode((string) $row->payload, true);
                if (! is_array($payload)) {
                    return;
                }
                $status = strtolower((string) ($payload['status'] ?? $row->status ?? ''));
                if ($status !== 'draft') {
                    return;
                }
                $payload['status'] = 'active';
                DB::table('platform_records')->where('id', $row->id)->update([
                    'status' => 'active',
                    'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
                ]);
            });
    }

    public function down(): void
    {
    }
};
