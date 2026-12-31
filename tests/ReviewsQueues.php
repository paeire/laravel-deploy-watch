<?php

namespace Paeire\LaravelDeployWatch\Tests;

use Illuminate\Support\Facades\Artisan;

trait ReviewsQueues
{
    private function queueReport(array $options = []): array
    {
        $code = Artisan::call('deploy-watch:queue', ['--json' => true, ...$options]);
        $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame($report['passes'] ? 0 : 1, $code);

        return $report;
    }

    private function upgrade(string $text): string
    {
        return str_replace(['Jobs\\V1', 'Jobs\\\\V1'], ['Jobs\\V2', 'Jobs\\\\V2'], $text);
    }
}
