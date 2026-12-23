<?php

namespace App\Providers\Filament;

use App\Filament\AvatarProviders\SkyBlueUiAvatarsProvider;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\Projects\Pages\ListProjects;
use App\Filament\Support\SectionNavigation;
use App\Http\Middleware\EnforceScheduledMaintenance;
use App\Http\Middleware\LockDatabaseDuringImport;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Enums\ThemeMode;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationBuilder;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Assets\Css;
use Filament\Support\Assets\Js;
use Filament\Support\Enums\Width;
use Filament\Tables\View\TablesRenderHook;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Vite;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Saade\FilamentFullCalendar\FilamentFullCalendarPlugin;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('')
            ->login()
            ->profile(EditProfile::class, isSimple: false)
            ->multiFactorAuthentication([
                AppAuthentication::make()
                    ->recoverable(),
            ])
            ->defaultThemeMode(ThemeMode::Dark)
            ->defaultAvatarProvider(SkyBlueUiAvatarsProvider::class)
            ->breadcrumbs(false)
            ->globalSearch(false)
            ->sidebarWidth('13rem')
            ->sidebarCollapsibleOnDesktop()
            ->navigation(fn (NavigationBuilder $builder): NavigationBuilder => $builder->items(SectionNavigation::sidebarItems()))
            ->maxContentWidth(Width::Full)
            ->renderHook(
                PanelsRenderHook::BODY_START,
                fn (): string => view('filament.partials.sidebar-default-collapsed')->render(),
            )
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_AFTER,
                fn (): string => view('filament.resources.projects.pages.topbar-project-sub-navigation')->render(),
            )
            ->renderHook(PanelsRenderHook::PAGE_START, fn (): string => view('filament.partials.section-sub-navigation')->render())
            ->renderHook(PanelsRenderHook::BODY_END, fn (): string => view('filament.partials.section-sidebar-menus')->render())
            ->renderHook(PanelsRenderHook::BODY_END, fn (): string => view('filament.partials.maintenance-notice')->render())
            ->renderHook(
                PanelsRenderHook::SIDEBAR_FOOTER,
                fn (): string => view('filament.partials.sidebar-app-version')->render(),
            )
            ->renderHook(
                TablesRenderHook::SELECTION_INDICATOR_ACTIONS_BEFORE,
                fn (): string => view('filament.projects.bulk-action-selector')->render(),
                scopes: ListProjects::class,
            )
            ->assets([
                Css::make('app-styles', Vite::asset('resources/css/app.css')),
                Js::make('app-scripts', Vite::asset('resources/js/app.js')),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([
                AccountWidget::class,
            ])
            ->plugin(
                FilamentFullCalendarPlugin::make()
                    ->locale('en-gb')
                    ->timezone((string) config('app.timezone'))
                    ->selectable(),
            )
            ->middleware([
                LockDatabaseDuringImport::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                EnforceScheduledMaintenance::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
