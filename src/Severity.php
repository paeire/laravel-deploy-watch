<?php

namespace Paeire\LaravelDeployWatch;

enum Severity: string
{
    case Warning = 'warning';
    case Error = 'error';
}
