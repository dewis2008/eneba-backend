<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\VerifyEmail as BaseNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

// Queue verification email after the account transaction commits //
class VerifyEmail extends BaseNotification implements ShouldQueueAfterCommit
{
    use Queueable;
}
