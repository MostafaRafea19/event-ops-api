<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\NotificationSender;
use App\Services\LogNotificationSender;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(NotificationSender::class, LogNotificationSender::class);
    }
}
