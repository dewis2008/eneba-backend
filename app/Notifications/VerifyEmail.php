<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail as BaseNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

class VerifyEmail extends BaseNotification implements ShouldQueueAfterCommit
{
    use Queueable;
}
