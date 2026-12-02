<?php

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Auth;
use App\Modules\System\Models\System;
use App\Helpers\SystemHelper;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // After a deploy the new scripts and styles load with one full reload (pages otherwise change in place: Turbo)
        \Illuminate\Support\Facades\Vite::useScriptTagAttributes(['data-turbo-track' => 'reload']);
        \Illuminate\Support\Facades\Vite::useStyleTagAttributes(['data-turbo-track' => 'reload']);

        // Mail from queued jobs, the scheduler and commands uses the platform SMTP card too (web and API requests get it
        // from ApplyIntegrations): no MAIL_* secrets in .env. Each job re-reads it, so a changed card needs no restart.
        if ($this->app->runningInConsole() && ! $this->app->runningUnitTests()) {
            $apply = function () {
                try {
                    \App\Services\Integrations::applyMail();
                } catch (\Throwable) {
                    // no database yet (install, first migrate): mail keeps the defaults
                }
            };
            $this->app->booted($apply);
            \Illuminate\Support\Facades\Event::listen(\Illuminate\Queue\Events\JobProcessing::class, $apply);
        }

        // Super admin bypasses every permission check
        Gate::before(function ($user, $ability) {
            if (method_exists($user, 'hasRole') && $user->hasRole('super_admin')) {
                return true;
            }
        });

        // Account emails use the Sharet email design (App\Mail\SharetMail)
        \Illuminate\Auth\Notifications\ResetPassword::toMailUsing(fn ($user, $token) => \App\Mail\SharetMail::passwordReset(
            url(route('password.reset', ['token' => $token, 'email' => $user->getEmailForPasswordReset()], false))
        )->to($user->email));
        \Illuminate\Auth\Notifications\VerifyEmail::toMailUsing(fn ($user, $url) => \App\Mail\SharetMail::verifyEmail($url)->to($user->email));

        // System model event listener
        if (class_exists(System::class)) {
            System::updated(function ($system) {
                SystemHelper::clearCache();
            });
        }

        $this->registerBladeDirectives();
    }

    protected function registerBladeDirectives(): void
    {
        // Role check
        Blade::if('role', function ($role) {
            return Auth::check() && Auth::user()->hasRole($role);
        });

        Blade::if('anyrole', function (...$roles) {
            return Auth::check() && Auth::user()->hasAnyRole($roles);
        });

        Blade::if('allroles', function (...$roles) {
            return Auth::check() && Auth::user()->hasAllRoles($roles);
        });

        // Sharet-specific checks
        Blade::if('admin', function () {
            return Auth::check() && Auth::user()->isAdmin();
        });

        Blade::if('waiting', function () {
            return Auth::check() && Auth::user()->isOnWaitingList();
        });

        Blade::if('onboarded', function () {
            return Auth::check() && Auth::user()->isOnboarded();
        });

        Blade::if('individual', function () {
            return Auth::check() && Auth::user()->isIndividual();
        });

        Blade::if('merchant', function () {
            return Auth::check() && Auth::user()->isMerchant();
        });

        Blade::if('business', function () {
            return Auth::check() && Auth::user()->isBusiness();
        });

        Blade::if('techie', function () {
            return Auth::check() && Auth::user()->isTechie();
        });
    }
}