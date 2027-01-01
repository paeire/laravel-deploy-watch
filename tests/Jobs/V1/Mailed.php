<?php

namespace Paeire\LaravelDeployWatch\Tests\Jobs\V1;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class Mailed extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Line $line) {}
}
