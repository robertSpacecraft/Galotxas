<?php

use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\CategoryArchiveController;
use App\Http\Controllers\Admin\CategoryCupParticipationController;
use App\Http\Controllers\Admin\CategoryEntryWithdrawalController;
use App\Http\Controllers\Admin\LeagueIncidentResolutionController;
use App\Http\Controllers\Admin\CategoryCompetitionExportController;
use App\Http\Controllers\Admin\CategoryController as AdminCategoryController;
use App\Http\Controllers\Admin\CategoryOfficialResultController;
use App\Http\Controllers\Admin\CategoryRegistrationController;
use App\Http\Controllers\Admin\CategoryTeamController;
use App\Http\Controllers\Admin\ChampionshipController as AdminChampionshipController;
use App\Http\Controllers\Admin\ChampionshipRegistrationController as AdminChampionshipRegistrationController;
use App\Http\Controllers\Admin\CmsBlockController;
use App\Http\Controllers\Admin\CmsNavigationItemController;
use App\Http\Controllers\Admin\CmsPageController;
use App\Http\Controllers\Admin\ContactRequestController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\EducationalActivityController;
use App\Http\Controllers\Admin\EducationalCenterController;
use App\Http\Controllers\Admin\GameMatchController;
use App\Http\Controllers\Admin\MatchConflictController;
use App\Http\Controllers\Admin\NewsArticleController;
use App\Http\Controllers\Admin\NewsArticleImageController;
use App\Http\Controllers\Admin\NewsArticlePreviewController;
use App\Http\Controllers\Admin\PlayerController;
use App\Http\Controllers\Admin\PublicIdentityAuthorizationController;
use App\Http\Controllers\Admin\RankingController as AdminRankingController;
use App\Http\Controllers\Admin\RegistrationRequestController;
use App\Http\Controllers\Admin\SchoolEnrollmentController;
use App\Http\Controllers\Admin\SchoolLevelController;
use App\Http\Controllers\Admin\SchoolLocationController;
use App\Http\Controllers\Admin\SchoolProgramController;
use App\Http\Controllers\Admin\SchoolScheduleController;
use App\Http\Controllers\Admin\SeasonController as AdminSeasonController;
use App\Http\Controllers\Admin\SponsorController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\VenueController;
use App\Http\Controllers\CompetitionImageController;
use App\Http\Middleware\IsAdmin;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome');

Route::prefix('admin')->group(function () {
    Route::middleware('guest')->group(function () {
        Route::get('/login', [AuthController::class, 'showLoginForm'])->name('admin.login');
        Route::post('/login', [AuthController::class, 'login'])
            ->middleware('throttle:admin.login')
            ->name('admin.login.submit');
    });

    Route::middleware(['auth', IsAdmin::class])->group(function () {
        Route::get('/', [DashboardController::class, 'index'])->name('admin.dashboard');
        Route::get('/registration-requests', [RegistrationRequestController::class, 'index'])
            ->name('admin.registration-requests.index');
        Route::post('/logout', [AuthController::class, 'logout'])->name('admin.logout');

        // Conflictos de resultados
        Route::get('/match-conflicts', [MatchConflictController::class, 'index'])
            ->name('admin.match-conflicts.index');
        Route::get('/match-conflicts/{gameMatch}', [MatchConflictController::class, 'show'])
            ->name('admin.match-conflicts.show');
        Route::post('/match-conflicts/{gameMatch}/resolve', [MatchConflictController::class, 'resolve'])
            ->name('admin.match-conflicts.resolve');

        // CMS
        Route::get('/cms/pages', [CmsPageController::class, 'index'])->name('admin.cms-pages.index');
        Route::get('/cms/pages/create', [CmsPageController::class, 'create'])->name('admin.cms-pages.create');
        Route::post('/cms/pages', [CmsPageController::class, 'store'])->name('admin.cms-pages.store');
        Route::get('/cms/pages/{cmsPage}', [CmsPageController::class, 'show'])->name('admin.cms-pages.show');
        Route::get('/cms/pages/{cmsPage}/edit', [CmsPageController::class, 'edit'])->name('admin.cms-pages.edit');
        Route::put('/cms/pages/{cmsPage}', [CmsPageController::class, 'update'])->name('admin.cms-pages.update');
        Route::get('/cms/pages/{cmsPage}/blocks/create', [CmsBlockController::class, 'create'])
            ->name('admin.cms-pages.blocks.create');
        Route::post('/cms/pages/{cmsPage}/blocks', [CmsBlockController::class, 'store'])
            ->name('admin.cms-pages.blocks.store');
        Route::get('/cms/pages/{cmsPage}/blocks/{cmsBlock}/edit', [CmsBlockController::class, 'edit'])
            ->name('admin.cms-pages.blocks.edit');
        Route::put('/cms/pages/{cmsPage}/blocks/{cmsBlock}', [CmsBlockController::class, 'update'])
            ->name('admin.cms-pages.blocks.update');
        Route::delete('/cms/pages/{cmsPage}/blocks/{cmsBlock}', [CmsBlockController::class, 'destroy'])
            ->name('admin.cms-pages.blocks.destroy');

        Route::get('/cms-navigation', [CmsNavigationItemController::class, 'index'])
            ->name('admin.cms-navigation.index');
        Route::get('/cms-navigation/create', [CmsNavigationItemController::class, 'create'])
            ->name('admin.cms-navigation.create');
        Route::post('/cms-navigation', [CmsNavigationItemController::class, 'store'])
            ->name('admin.cms-navigation.store');
        Route::get('/cms-navigation/{cmsNavigationItem}/edit', [CmsNavigationItemController::class, 'edit'])
            ->name('admin.cms-navigation.edit');
        Route::put('/cms-navigation/{cmsNavigationItem}', [CmsNavigationItemController::class, 'update'])
            ->name('admin.cms-navigation.update');
        Route::delete('/cms-navigation/{cmsNavigationItem}', [CmsNavigationItemController::class, 'destroy'])
            ->name('admin.cms-navigation.destroy');

        // Noticias
        Route::get('/news-articles/{newsArticle}/image', [NewsArticleController::class, 'image'])
            ->name('admin.news-articles.image');
        Route::get('/news-articles/{newsArticle}/preview', [NewsArticlePreviewController::class, 'show'])
            ->name('admin.news-articles.preview');
        Route::get('/news-articles/{newsArticle}/social-image', [NewsArticlePreviewController::class, 'socialImage'])
            ->name('admin.news-articles.social-image');
        Route::post('/news-articles/{newsArticle}/images', [NewsArticleImageController::class, 'store'])
            ->name('admin.news-articles.images.store');
        Route::get('/news-articles/{newsArticle}/images/{image}', [NewsArticleImageController::class, 'show'])
            ->scopeBindings()
            ->name('admin.news-articles.images.show');
        Route::resource('news-articles', NewsArticleController::class)
            ->except('show')
            ->names('admin.news-articles');

        // Colaboradores
        Route::get('/sponsors/{sponsor}/logo', [SponsorController::class, 'logo'])
            ->name('admin.sponsors.logo');
        Route::resource('sponsors', SponsorController::class)
            ->except('show')
            ->names('admin.sponsors');

        // Contacto
        Route::get('/contact-requests', [ContactRequestController::class, 'index'])
            ->name('admin.contact-requests.index');
        Route::get('/contact-requests/{contactRequest}', [ContactRequestController::class, 'show'])
            ->name('admin.contact-requests.show');
        Route::post(
            '/contact-requests/{contactRequest}/mark-as-read',
            [ContactRequestController::class, 'markAsRead']
        )->name('admin.contact-requests.mark-as-read');
        Route::post(
            '/contact-requests/{contactRequest}/close',
            [ContactRequestController::class, 'close']
        )->name('admin.contact-requests.close');
        Route::post(
            '/contact-requests/{contactRequest}/retry-notification',
            [ContactRequestController::class, 'retryNotification']
        )->name('admin.contact-requests.retry-notification');
        Route::post(
            '/contact-requests/{contactRequest}/retention-hold',
            [ContactRequestController::class, 'placeRetentionHold']
        )->name('admin.contact-requests.retention-hold');
        Route::post(
            '/contact-requests/{contactRequest}/release-retention-hold',
            [ContactRequestController::class, 'releaseRetentionHold']
        )->name('admin.contact-requests.release-retention-hold');
        Route::post(
            '/contact-requests/{contactRequest}/anonymize',
            [ContactRequestController::class, 'anonymize']
        )->name('admin.contact-requests.anonymize');

        // Autorizaciones de identidad pública de menores
        Route::get(
            '/public-identity-authorizations',
            [PublicIdentityAuthorizationController::class, 'index']
        )->name('admin.public-identity-authorizations.index');
        Route::get(
            '/public-identity-authorizations/{publicIdentityAuthorization}',
            [PublicIdentityAuthorizationController::class, 'show']
        )->name('admin.public-identity-authorizations.show');
        Route::post(
            '/public-identity-authorizations/{publicIdentityAuthorization}/link-player',
            [PublicIdentityAuthorizationController::class, 'linkPlayer']
        )->name('admin.public-identity-authorizations.link-player');
        Route::post(
            '/public-identity-authorizations/{publicIdentityAuthorization}/record-assent',
            [PublicIdentityAuthorizationController::class, 'recordAssent']
        )->name('admin.public-identity-authorizations.record-assent');
        Route::post(
            '/public-identity-authorizations/{publicIdentityAuthorization}/approve',
            [PublicIdentityAuthorizationController::class, 'approve']
        )->name('admin.public-identity-authorizations.approve');
        Route::post(
            '/public-identity-authorizations/{publicIdentityAuthorization}/deny',
            [PublicIdentityAuthorizationController::class, 'deny']
        )->name('admin.public-identity-authorizations.deny');
        Route::post(
            '/public-identity-authorizations/{publicIdentityAuthorization}/revoke',
            [PublicIdentityAuthorizationController::class, 'revoke']
        )->name('admin.public-identity-authorizations.revoke');
        Route::post(
            '/public-identity-authorizations/{publicIdentityAuthorization}/resend',
            [PublicIdentityAuthorizationController::class, 'resend']
        )
            ->middleware('throttle:public-identity-admin-resend')
            ->name('admin.public-identity-authorizations.resend');

        // Pistas
        Route::get('/venues', [VenueController::class, 'index'])->name('admin.venues.index');
        Route::get('/venues/create', [VenueController::class, 'create'])->name('admin.venues.create');
        Route::post('/venues', [VenueController::class, 'store'])->name('admin.venues.store');
        Route::get('/venues/{venue}/edit', [VenueController::class, 'edit'])->name('admin.venues.edit');
        Route::put('/venues/{venue}', [VenueController::class, 'update'])->name('admin.venues.update');
        Route::delete('/venues/{venue}', [VenueController::class, 'destroy'])->name('admin.venues.destroy');

        // Escuela de Galotxas
        Route::prefix('school')->name('admin.school.')->group(function () {
            Route::resource('enrollments', SchoolEnrollmentController::class)
                ->except('destroy');
            Route::post(
                'enrollments/{enrollment}/approve',
                [SchoolEnrollmentController::class, 'approve']
            )->name('enrollments.approve');
            Route::post(
                'enrollments/{enrollment}/reject',
                [SchoolEnrollmentController::class, 'reject']
            )->name('enrollments.reject');
            Route::post(
                'enrollments/{enrollment}/withdraw',
                [SchoolEnrollmentController::class, 'withdraw']
            )->name('enrollments.withdraw');
            Route::post(
                'enrollments/{enrollment}/reassign-level',
                [SchoolEnrollmentController::class, 'reassignLevel']
            )->name('enrollments.reassign-level');
            Route::post(
                'enrollments/{enrollment}/retention-hold',
                [SchoolEnrollmentController::class, 'placeRetentionHold']
            )->name('enrollments.retention-hold');
            Route::post(
                'enrollments/{enrollment}/release-retention-hold',
                [SchoolEnrollmentController::class, 'releaseRetentionHold']
            )->name('enrollments.release-retention-hold');
            Route::post(
                'enrollments/{enrollment}/anonymize',
                [SchoolEnrollmentController::class, 'anonymize']
            )->name('enrollments.anonymize');
            Route::resource('programs', SchoolProgramController::class)->except('show');
            Route::resource('levels', SchoolLevelController::class)->except('show');
            Route::resource('locations', SchoolLocationController::class)->except('show');
            Route::resource('schedules', SchoolScheduleController::class)->except('show');
            Route::resource(
                'educational-centers',
                EducationalCenterController::class
            );
            Route::post(
                'educational-activities/{educational_activity}/complete',
                [EducationalActivityController::class, 'complete']
            )->name('educational-activities.complete');
            Route::post(
                'educational-activities/{educational_activity}/cancel',
                [EducationalActivityController::class, 'cancel']
            )->name('educational-activities.cancel');
            Route::resource(
                'educational-activities',
                EducationalActivityController::class
            );
        });

        // Temporadas
        Route::get('/seasons/{season}/image', [CompetitionImageController::class, 'season'])->name('admin.seasons.image');
        Route::get('/championships/{championship}/image', [CompetitionImageController::class, 'championship'])->name('admin.championships.image');
        Route::get('/categories/{category}/image', [CompetitionImageController::class, 'category'])->name('admin.categories.image');

        Route::get('/seasons', [AdminSeasonController::class, 'index'])->name('admin.seasons.index');
        Route::get('/seasons/create', [AdminSeasonController::class, 'create'])->name('admin.seasons.create');
        Route::post('/seasons', [AdminSeasonController::class, 'store'])->name('admin.seasons.store');
        Route::get('/seasons/{season}/edit', [AdminSeasonController::class, 'edit'])->name('admin.seasons.edit');
        Route::put('/seasons/{season}', [AdminSeasonController::class, 'update'])->name('admin.seasons.update');
        Route::delete('/seasons/{season}', [AdminSeasonController::class, 'destroy'])->name('admin.seasons.destroy');

        Route::get('/seasons/{season}/championships', [AdminSeasonController::class, 'championships'])
            ->name('admin.seasons.championships');

        Route::get('/seasons/{season}/championships/create', [AdminChampionshipController::class, 'create'])->name('admin.championships.create');
        Route::post('/seasons/{season}/championships', [AdminChampionshipController::class, 'store'])->name('admin.championships.store');

        Route::get('/seasons/{season}', [AdminSeasonController::class, 'show'])
            ->name('admin.seasons.show');

        // Campeonatos
        Route::get('/championships', [AdminChampionshipController::class, 'index'])->name('admin.championships.index');
        Route::get('/championships/{championship}', [AdminChampionshipController::class, 'show'])
            ->name('admin.championships.show');
        Route::get('/championships/{championship}/edit', [AdminChampionshipController::class, 'edit'])->name('admin.championships.edit');
        Route::put('/championships/{championship}', [AdminChampionshipController::class, 'update'])->name('admin.championships.update');
        Route::delete('/championships/{championship}', [AdminChampionshipController::class, 'destroy'])->name('admin.championships.destroy');

        // Campeonatos (aprobación)
        Route::post(
            '/championships/{championship}/registration-requests/approve-all',
            [AdminChampionshipRegistrationController::class, 'approveAllPending']
        )->name('admin.championships.registration-requests.approve-all');

        Route::post(
            '/championships/{championship}/registration-requests/{registrationRequest}/approve',
            [AdminChampionshipRegistrationController::class, 'approve']
        )->name('admin.championships.registration-requests.approve');

        Route::post(
            '/championships/{championship}/registration-requests/{registrationRequest}/reject',
            [AdminChampionshipRegistrationController::class, 'reject']
        )->name('admin.championships.registration-requests.reject');

        Route::post(
            '/championships/{championship}/registration-requests/{registrationRequest}/mark-as-pending',
            [AdminChampionshipRegistrationController::class, 'markAsPending']
        )->name('admin.championships.registration-requests.mark-as-pending');

        Route::post(
            '/championships/{championship}/registration-requests/{registrationRequest}/payment-status',
            [AdminChampionshipRegistrationController::class, 'updatePaymentStatus']
        )->name('admin.championships.registration-requests.update-payment-status');

        // Categorías
        Route::get('/championships/{championship}/categories', [AdminCategoryController::class, 'index'])
            ->name('admin.championships.categories');
        Route::get('/championships/{championship}/categories/create', [AdminCategoryController::class, 'create'])
            ->name('admin.categories.create');
        Route::post('/championships/{championship}/categories', [AdminCategoryController::class, 'store'])
            ->name('admin.categories.store');

        Route::get('/categories/{category}/export', CategoryCompetitionExportController::class)
            ->name('admin.categories.export');
        Route::get('/categories/{category}/archive/{action}', [CategoryArchiveController::class, 'preview'])
            ->whereIn('action', ['archived', 'reactivated'])->name('admin.categories.archive.preview');
        Route::post('/categories/{category}/archive/{action}', [CategoryArchiveController::class, 'confirm'])
            ->whereIn('action', ['archived', 'reactivated'])->name('admin.categories.archive.confirm');
        Route::get('/categories/{category}', [AdminCategoryController::class, 'show'])
            ->name('admin.categories.show');
        Route::controller(CategoryCupParticipationController::class)
            ->prefix('/categories/{category}/cup-participation')
            ->name('admin.categories.cup-participation.')
            ->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::post('/preview', 'preview')->name('preview');
                Route::post('/confirm', 'confirm')->name('confirm');
            });
        Route::controller(CategoryEntryWithdrawalController::class)
            ->prefix('/categories/{category}/league-withdrawals')
            ->name('admin.categories.league-withdrawals.')
            ->group(function (): void {
                Route::get('/', 'index')->name('index');
                Route::post('/preview', 'preview')->name('preview');
                Route::post('/confirm', 'confirm')->name('confirm');
            });
        Route::controller(LeagueIncidentResolutionController::class)
            ->prefix('/categories/{category}/league-incidents')
            ->name('admin.categories.league-incidents.')
            ->group(function (): void {
                Route::post('/preview', 'preview')->name('preview');
                Route::post('/confirm', 'confirm')->name('confirm');
            });
        Route::post(
            '/categories/{category}/official-results/league/officialize',
            [CategoryOfficialResultController::class, 'officializeLeague']
        )->name('admin.categories.official-results.league.officialize');
        Route::post(
            '/categories/{category}/official-results/cup/officialize',
            [CategoryOfficialResultController::class, 'officializeCup']
        )->name('admin.categories.official-results.cup.officialize');
        Route::get(
            '/categories/{category}/official-results/{officialResult}',
            [CategoryOfficialResultController::class, 'show']
        )->scopeBindings()->name('admin.categories.official-results.show');
        Route::get(
            '/categories/{category}/official-results/{officialResult}/reopen',
            [CategoryOfficialResultController::class, 'reopenForm']
        )->scopeBindings()->name('admin.categories.official-results.reopen.form');
        Route::post(
            '/categories/{category}/official-results/{officialResult}/reopen',
            [CategoryOfficialResultController::class, 'reopen']
        )->scopeBindings()->name('admin.categories.official-results.reopen');
        Route::get('/categories/{category}/edit', [AdminCategoryController::class, 'edit'])
            ->name('admin.categories.edit');
        Route::put('/categories/{category}', [AdminCategoryController::class, 'update'])
            ->name('admin.categories.update');
        Route::delete('/categories/{category}', [AdminCategoryController::class, 'destroy'])
            ->name('admin.categories.destroy');

        Route::post('categories/{category}/registrations', [CategoryRegistrationController::class, 'store'])
            ->name('admin.categories.registrations.store');
        Route::delete('categories/{category}/registrations/{registration}', [CategoryRegistrationController::class, 'destroy'])
            ->name('admin.categories.registrations.destroy');

        Route::post('/categories/{category}/teams', [CategoryTeamController::class, 'store'])
            ->name('admin.categories.teams.store');
        Route::delete('/categories/{category}/teams/{team}', [CategoryTeamController::class, 'destroy'])
            ->name('admin.categories.teams.destroy');

        Route::post('/championships/{championship}/generate-league', [AdminChampionshipController::class, 'generateLeague'])
            ->name('admin.championships.generate-league');

        Route::patch('/categories/{category}/matches/{match}', [GameMatchController::class, 'update'])
            ->name('admin.categories.matches.update');

        Route::post('/categories/{category}/generate-cup', [AdminCategoryController::class, 'generateCup'])
            ->name('admin.categories.generate-cup');

        Route::delete('/categories/{category}/cup', [AdminCategoryController::class, 'deleteCup'])
            ->name('admin.categories.delete-cup');
        Route::post('/categories/{category}/generate-finals', [AdminCategoryController::class, 'generateFinals'])
            ->name('admin.categories.generate-finals');

        // Ranking
        Route::get('/rankings/history', [AdminRankingController::class, 'historical'])
            ->name('admin.rankings.history');

        // Jugadores
        Route::get('/players', [PlayerController::class, 'index'])
            ->name('admin.players.index');
        Route::get('/players/create', [PlayerController::class, 'create'])
            ->name('admin.players.create');
        Route::post(
            '/players/{player}/public-identity-authorizations',
            [PublicIdentityAuthorizationController::class, 'storeForPlayer']
        )->name('admin.players.public-identity-authorizations.store');
        Route::get('/players/{player}', [PlayerController::class, 'show'])
            ->name('admin.players.show');
        Route::post('/players', [PlayerController::class, 'store'])
            ->name('admin.players.store');
        Route::get('/players/{player}/edit', [PlayerController::class, 'edit'])
            ->name('admin.players.edit');
        Route::put('/players/{player}', [PlayerController::class, 'update'])
            ->name('admin.players.update');
        Route::delete('/players/{player}', [PlayerController::class, 'destroy'])
            ->name('admin.players.destroy');

        // Usuarios
        Route::get('/users', [UserController::class, 'index'])
            ->name('admin.users.index');
        Route::get('/users/create', [UserController::class, 'create'])
            ->name('admin.users.create');
        Route::get('/users/{user}', [UserController::class, 'show'])
            ->name('admin.users.show');
        Route::post('/users', [UserController::class, 'store'])
            ->name('admin.users.store');
        Route::get('/users/{user}/edit', [UserController::class, 'edit'])
            ->name('admin.users.edit');
        Route::put('/users/{user}', [UserController::class, 'update'])
            ->name('admin.users.update');
        Route::delete('/users/{user}', [UserController::class, 'destroy'])
            ->name('admin.users.destroy');
    });
});
