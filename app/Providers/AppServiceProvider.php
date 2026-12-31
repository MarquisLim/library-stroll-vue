<?php

namespace App\Providers;

use App\Models\Message;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\ServiceProvider;
use Inertia\Inertia;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(\App\Services\DemoContent\SourceHttp::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(UrlGenerator $url)
    {
        if (app()->environment('production')) {
            $url->forceScheme('https');
        }
        // HTTP URLs must follow the request host. APP_URL remains the console fallback.

        Inertia::share([
            'conversationIds' => function () {
                $user = auth()->user();

                return $user ? $user->conversations()->pluck('id')->all() : [];
            },
            'unreadCount' => function () {
                $user = auth()->user();
                if (! $user) {
                    return 0;
                }

                return Message::join('conversation_user', 'conversation_user.conversation_id', '=', 'messages.conversation_id')
                    ->where('conversation_user.user_id', $user->id)
                    ->unreadBy($user->id)->count();
            },
            'unreadNotificationsCount' => fn () => auth()->user()?->unreadNotifications()->count() ?? 0,
        ]);
    }
}
