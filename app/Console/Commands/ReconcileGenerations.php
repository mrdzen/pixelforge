<?php

namespace App\Console\Commands;

use App\Actions\Generation\ReconcileGenerations as Reconcile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('pixelforge:reconcile')]
#[Description('Bring unfinished generations in line with Pixelforge (polling, lost create responses, lost jobs).')]
class ReconcileGenerations extends Command
{
    public function handle(Reconcile $reconcile): int
    {
        $reconcile->handle();

        $this->info('Reconciled.');

        return self::SUCCESS;
    }
}
