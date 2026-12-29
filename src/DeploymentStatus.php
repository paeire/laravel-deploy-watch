<?php

namespace Paeire\LaravelDeployWatch;

enum DeploymentStatus: string
{
    case Running = 'running';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case RolledBack = 'rolled_back';
}
