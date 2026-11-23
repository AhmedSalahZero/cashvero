<?php

namespace App\Http;

use App\Http\Middleware\CashManagementMiddleware;
use App\Http\Middleware\CheckIfAccountExpired;

use Illuminate\Foundation\Http\Kernel as HttpKernel;

class Kernel extends HttpKernel
{
  
    protected $middleware = [
        \App\Http\Middleware\CheckForMaintenanceMode::class,
        \Illuminate\Foundation\Http\Middleware\ValidatePostSize::class,
        \App\Http\Middleware\TrimStrings::class,
        \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
    ];

  
    protected $middlewareGroups = [
        'web' => [
            \App\Http\Middleware\SecurityHeaders::class,
            \App\Http\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            // \Illuminate\Session\Middleware\AuthenticateSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \App\Http\Middleware\VerifyCsrfToken::class,

            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \App\Http\Middleware\EnsureRouteModelsBelongToCompany::class,
            \App\Http\Middleware\canViewCurrentCompany::class,
            /**
             * Central backend authorization — must sit AFTER
             * SubstituteBindings (so the route and its bound models are
             * resolved) and after the company-scoping middleware above,
             * so a 403 for "wrong company" still wins over a 403 for
             * "wrong permission". Sits BEFORE HandleInertiaRequests so a
             * denied request never pays to build the sidebar.
             *
             * Requests without an authenticated user pass straight
             * through; the `auth` route middleware rejects those.
             */
            \App\Http\Middleware\EnforcePermission::class,
            \App\Http\Middleware\HandleInertiaRequests::class,
            /**
             * بيسجل في logs كل صفحة المستخدم بيفتحها جوه شركة. آخر واحد
             * عشان يشوف الرد بعد ما الصلاحيات تعدّي.
             */
            \App\Http\Middleware\RecordSectionVisit::class,
        ],

        'api' => [
            'throttle:60,1',
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
        ],
    ];

    protected $routeMiddleware = [
        'auth' => \App\Http\Middleware\Authenticate::class,
        'auth.basic' => \Illuminate\Auth\Middleware\AuthenticateWithBasicAuth::class,
        'bindings' => \Illuminate\Routing\Middleware\SubstituteBindings::class,
        'cache.headers' => \Illuminate\Http\Middleware\SetCacheHeaders::class,
        'can' => \Illuminate\Auth\Middleware\Authorize::class,
        'guest' => \App\Http\Middleware\RedirectIfAuthenticated::class,
        'password.confirm' => \Illuminate\Auth\Middleware\RequirePassword::class,
        'signed' => \Illuminate\Routing\Middleware\ValidateSignature::class,
        'throttle' => \Illuminate\Routing\Middleware\ThrottleRequests::class,
        'verified' => \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
        /**** OTHER MIDDLEWARE ****/
        'localize'                => \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRoutes::class,
        'localizationRedirect'    => \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter::class,
        'localeSessionRedirect'   => \Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect::class,
        'localeCookieRedirect'    => \Mcamara\LaravelLocalization\Middleware\LocaleCookieRedirect::class,
        'localeViewPath'          => \Mcamara\LaravelLocalization\Middleware\LaravelLocalizationViewPath::class,
        'checkIfAccountExpired'          => CheckIfAccountExpired::class,
		'isCashManagement'=>CashManagementMiddleware::class,
		/**
		 * Explicit per-route guard, e.g. ->middleware('permission:role.update').
		 * Accepts several keys meaning "any of".
		 */
		'permission'      => \App\Http\Middleware\RequirePermission::class,
		'noLocalPartnersForOdoo' => \App\Http\Middleware\PreventLocalPartnerCreationForOdooCompanies::class,
		/**
		 * * عمليات خطاب الضمان : شركة مربوطة بأودو ومستخدم مالوش بيانات أودو
		 */
		'lgOdooUser' => \App\Http\Middleware\RequireOdooUserForOdooCompanyLetterOfGuarantee::class,

    ];
}
