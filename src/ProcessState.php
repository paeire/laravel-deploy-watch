<?php

namespace Paeire\LaravelDeployWatch;

enum ProcessState: string
{
    case Current = 'current';
    case Finishing = 'finishing';
    case Outdated = 'outdated';
    case OldImage = 'old_image';
    case Silent = 'silent';
    case Unknown = 'unknown';
}
