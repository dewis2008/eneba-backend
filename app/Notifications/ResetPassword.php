<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword as BaseNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;

class ResetPassword extends BaseNotification implements ShouldBeEncrypted, ShouldQueueAfterCommit
{
    use Queueable;
}
