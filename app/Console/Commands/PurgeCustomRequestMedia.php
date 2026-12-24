<?php

namespace App\Console\Commands;

use App\Services\App\CustomRequestRetentionService;
use Illuminate\Console\Command;

class PurgeCustomRequestMedia extends Command
{
    protected $signature = 'custom-requests:purge-expired';

    protected $description = 'حذف صور وصوتيات ومحادثات «على كيفك» بعد استلام الطلب وانتهاء مدة الاحتفاظ';

    public function handle(CustomRequestRetentionService $retention): int
    {
        $r = $retention->purge();
        $this->info("Requests: {$r['requests']} | Files: {$r['files']} | Messages: {$r['messages']} | Failed: {$r['failed']}");

        return $r['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}
