<?php

use App\Http\Controllers\Admin\BookingController;
use App\Http\Controllers\Admin\ClientVerificationController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DisputeController;
use App\Http\Controllers\Admin\ProviderServiceController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\ServiceCategoryController;
use App\Http\Controllers\Admin\ServiceController;
use App\Http\Controllers\Admin\TestimonialController as AdminTestimonialController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\VerificationController;
use App\Http\Controllers\Admin\WorkerController as AdminWorkerController;
use App\Http\Controllers\Api\ChatBotController;
use App\Http\Controllers\Api\LocationController;
use App\Http\Controllers\Api\PasswordOtpController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\SuggestionController;
use App\Http\Controllers\Auth\CompleteProfileController;
use App\Http\Controllers\Auth\EmailOtpController;
use App\Http\Controllers\Auth\ForgotPasswordController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\RegisterController;
use App\Http\Controllers\Auth\ResetPasswordController;
use App\Http\Controllers\Auth\SocialAuthController;
use App\Http\Controllers\Client\AddressController;
use App\Http\Controllers\Client\ClientController;
use App\Http\Controllers\Client\IdentityVerificationController;
use App\Http\Controllers\Client\WorkerController as ClientWorkerController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\TestimonialController;
use App\Http\Controllers\Worker\MyServicesController;
use App\Http\Controllers\Worker\PublicWorkerController;
use App\Http\Controllers\Worker\WorkerController;
use App\Http\Controllers\Worker\WorkerDashboardController;
use Illuminate\Foundation\Auth\EmailVerificationRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

Route::get('/', [HomeController::class, 'index'])->name('home');

Route::get('/locale/{locale}', [LocaleController::class, 'switch'])->name('locale.switch');

// Social Authentication (Google & Facebook)
Route::get('/auth/{provider}/redirect', [SocialAuthController::class, 'redirectToProvider'])->name('auth.social.redirect');
Route::get('/auth/{provider}/callback', [SocialAuthController::class, 'handleProviderCallback'])->name('social.callback');

// Google Registration (separate from login flow)
Route::get('/auth/google/register/redirect', [SocialAuthController::class, 'redirectToGoogleRegister'])->name('auth.google.register.redirect');
Route::get('/auth/google/register/callback', [SocialAuthController::class, 'handleGoogleRegisterCallback'])->name('auth.google.register.callback');
Route::get('/auth/google/register/form', [SocialAuthController::class, 'showGoogleRegistrationForm'])->name('auth.google.register.form');
Route::post('/auth/google/register/complete', [SocialAuthController::class, 'completeGoogleRegistration'])->middleware('throttle:google-register')->name('auth.google.register.complete');

// Facebook Registration (separate from login flow)
Route::get('/auth/facebook/register/redirect', [SocialAuthController::class, 'redirectToFacebookRegister'])->name('auth.facebook.register.redirect');
Route::get('/auth/facebook/register/callback', [SocialAuthController::class, 'handleFacebookRegisterCallback'])->name('auth.facebook.register.callback');
Route::get('/auth/facebook/register/form', [SocialAuthController::class, 'showFacebookRegistrationForm'])->name('auth.facebook.register.form');
Route::post('/auth/facebook/register/complete', [SocialAuthController::class, 'completeFacebookRegistration'])->middleware('throttle:google-register')->name('auth.facebook.register.complete');

Route::get('/workers/{worker}', [PublicWorkerController::class, 'show'])->name('workers.public.show');

// Shareable worker profile link, e.g. /worker/ID-4K7QP
Route::get('/worker/{code}', [PublicWorkerController::class, 'showByCode'])
    ->where('code', 'ID-[A-Z0-9]{4,12}')
    ->name('workers.share');

Route::get('/search', [SearchController::class, 'index'])->name('search');

Route::get('/services', function () {
    return redirect('/#services');
})->name('services.index');

Route::get('/login', [LoginController::class, 'create'])->name('login');
Route::post('/login', [LoginController::class, 'store'])
    ->middleware('throttle:login');
Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
Route::get('/register', [RegisterController::class, 'create'])->name('register');
Route::post('/register', [RegisterController::class, 'store'])
    ->middleware('throttle:register');

Route::get('/forgot-password', [ForgotPasswordController::class, 'create'])->name('password.request');
Route::post('/forgot-password', [ForgotPasswordController::class, 'store'])->name('password.email');
Route::get('/reset-password/{token}', [ResetPasswordController::class, 'create'])->name('password.reset');
Route::post('/reset-password', [ResetPasswordController::class, 'store'])->name('password.update');

Route::middleware(['auth', 'verified', 'no-cache'])->prefix('client')->name('client.')->group(function () {
    Route::get('/dashboard', [ClientController::class, 'dashboard'])->name('dashboard');
    Route::get('/dashboard/notifications', [ClientController::class, 'notifications'])->name('dashboard.notifications');
    Route::post('/notifications/{notification}/read', [ClientController::class, 'markNotificationRead'])->name('notifications.read');
    Route::post('/notifications/read-all', [ClientController::class, 'markAllNotificationsRead'])->name('notifications.read-all');
    Route::get('/workers', [ClientWorkerController::class, 'index'])->name('workers');
    Route::get('/workers/{worker}', [ClientWorkerController::class, 'show'])->name('workers.show');
    Route::get('/workers/{worker}/check-schedule', [ClientController::class, 'checkScheduleConflict'])->name('workers.check-schedule');
    Route::get('/bookings', [ClientController::class, 'bookings'])->name('bookings');
    Route::get('/bookings/{booking}/track', [ClientController::class, 'trackLiveLocation'])->name('bookings.track');
    Route::post('/bookings', [ClientController::class, 'storeBooking'])->middleware('throttle:10,1')->name('bookings.store');
    Route::post('/bookings/{booking}/cancel', [ClientController::class, 'cancelBooking'])->name('bookings.cancel');
    Route::post('/bookings/{booking}/review', [ClientController::class, 'submitReview'])->name('bookings.review');
    Route::post('/bookings/{booking}/report', [ClientController::class, 'reportWorker'])->middleware('throttle:3,1')->name('bookings.report');
    Route::post('/bookings/{booking}/reschedule', [ClientController::class, 'rescheduleRequest'])->name('bookings.reschedule');
    Route::post('/bookings/{booking}/reschedule-respond', [ClientController::class, 'respondReschedule'])->name('bookings.reschedule-respond');
    Route::post('/bookings/{booking}/respond-scope-amendment', [ClientController::class, 'respondScopeAmendment'])->name('bookings.respond-scope-amendment');
    Route::post('/bookings/{booking}/respond-team-suggestion', [ClientController::class, 'respondTeamSuggestion'])->name('bookings.respond-team-suggestion');
    Route::post('/bookings/{booking}/mark-complete', [ClientController::class, 'markJobComplete'])->name('bookings.mark-complete');
    Route::post('/bookings/{booking}/confirm-complete', [ClientController::class, 'confirmJobCompletion'])->name('bookings.confirm-complete');
    Route::post('/bookings/{booking}/pay-down-payment', [ClientController::class, 'payDownPayment'])->name('bookings.pay-down-payment');
    Route::get('/messages', [ClientController::class, 'messages'])->name('messages');
    Route::get('/messages/start', [ClientController::class, 'startConversation'])->name('messages.start');
    Route::get('/messages/poll/{conversation}', [ClientController::class, 'pollMessages'])->middleware('throttle:30,1')->name('messages.poll');
    Route::post('/messages/send', [ClientController::class, 'sendMessage'])->middleware('throttle:30,1')->name('messages.send');
    Route::post('/messages/{conversation}/read', [ClientController::class, 'markMessagesRead'])->name('messages.read');
    Route::get('/reviews', [ClientController::class, 'reviews'])->name('reviews');
    Route::get('/suggestions', [ClientController::class, 'suggestions'])->name('suggestions');
    Route::get('/account/profile', [ClientController::class, 'profile'])->name('account.profile');
    Route::get('/account/addresses', [AddressController::class, 'index'])->name('account.addresses');
    Route::post('/account/addresses', [AddressController::class, 'store'])->name('account.addresses.store');
    Route::put('/account/addresses/{address}', [AddressController::class, 'update'])->name('account.addresses.update');
    Route::delete('/account/addresses/{address}', [AddressController::class, 'destroy'])->name('account.addresses.destroy');
    Route::patch('/account/addresses/{address}/default', [AddressController::class, 'setDefault'])->name('account.addresses.default');

    Route::get('/testimonials', [TestimonialController::class, 'index'])->name('testimonials.index');
    Route::get('/testimonials/create', [TestimonialController::class, 'create'])->name('testimonials.create');
    Route::post('/testimonials', [TestimonialController::class, 'store'])->name('testimonials.store');

    Route::get('/account/identity', [IdentityVerificationController::class, 'show'])->name('account.identity');
    Route::post('/account/identity', [IdentityVerificationController::class, 'store'])->middleware('throttle:6,1')->name('account.identity.store');
});

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/password-otp/send', [PasswordOtpController::class, 'send']);
    Route::post('/password-otp/verify', [PasswordOtpController::class, 'verify']);
    Route::post('/email-otp/send', [EmailOtpController::class, 'sendOtp'])
        ->middleware('throttle:email-otp-send');
    Route::post('/email-otp/verify', [EmailOtpController::class, 'verifyOtp'])
        ->middleware('throttle:email-otp-verify');
    Route::put('/api/profile', [ProfileController::class, 'updateProfile']);
    Route::put('/api/preferences', [ProfileController::class, 'updatePreferences']);
    Route::post('/api/profile/avatar', [ProfileController::class, 'uploadAvatar']);
    Route::post('/api/location/reverse', [LocationController::class, 'reverseGeocode']);
    Route::post('/api/location', [LocationController::class, 'store']);
});

// Chatbot (public + authenticated)
Route::post('/api/chat', [ChatBotController::class, '__invoke'])
    ->middleware('throttle:chatbot');

// Suggestions (authenticated) — uses ML + AI for worker recommendations
Route::middleware('auth')->post('/api/chat/suggest', [SuggestionController::class, '__invoke']);

Route::middleware(['auth', 'verified', 'worker', 'no-cache'])->prefix('worker')->name('worker.')->group(function () {
    Route::get('/complete-profile', [CompleteProfileController::class, 'show'])->name('complete-profile');
    Route::post('/complete-profile', [CompleteProfileController::class, 'store'])->name('complete-profile.store');

    Route::get('/dashboard', [WorkerController::class, 'dashboard'])->name('dashboard');
    Route::get('/dashboard/notifications', [WorkerController::class, 'notifications'])->name('dashboard.notifications');
    Route::post('/notifications/{notification}/read', [WorkerController::class, 'markNotificationRead'])->name('notifications.read');
    Route::post('/notifications/read-all', [WorkerController::class, 'markAllNotificationsRead'])->name('notifications.read-all');
    Route::get('/jobs', [WorkerController::class, 'jobs'])->name('jobs');
    Route::get('/schedule', [WorkerController::class, 'schedule'])->name('schedule');
    Route::get('/calendar/data', [WorkerController::class, 'calendarData'])->name('calendar.data');
    Route::get('/calendar/route', [WorkerController::class, 'dailyRoute'])->name('calendar.route');
    Route::get('/calendar/optimize-route', [WorkerController::class, 'optimizeRoute'])->name('calendar.optimize-route');
    Route::get('/messages', [WorkerController::class, 'messages'])->name('messages');
    Route::get('/messages/start', [WorkerController::class, 'startConversation'])->name('messages.start');
    Route::get('/messages/poll/{conversation}', [WorkerController::class, 'pollMessages'])->middleware('throttle:30,1')->name('messages.poll');
    Route::post('/messages/send', [WorkerController::class, 'sendMessage'])->middleware('throttle:30,1')->name('messages.send');
    Route::post('/messages/{conversation}/read', [WorkerController::class, 'markMessagesRead'])->name('messages.read');
    Route::get('/earnings', [WorkerController::class, 'earnings'])->name('earnings');
    Route::get('/earnings/export', [WorkerController::class, 'exportEarnings'])->name('earnings.export');
    Route::get('/profile', [WorkerController::class, 'profile'])->name('profile');
    Route::put('/profile', [WorkerController::class, 'updateProfile'])->name('profile.update');
    Route::post('/profile/avatar', [WorkerController::class, 'uploadAvatar'])->name('profile.avatar');
    Route::post('/profile/portfolio', [WorkerController::class, 'uploadPortfolio'])->name('profile.portfolio');
    Route::delete('/profile/portfolio/{id}', [WorkerController::class, 'deletePortfolio'])->name('profile.portfolio.delete');
    Route::post('/profile/document', [WorkerController::class, 'uploadDocument'])->name('profile.document');
    Route::get('/documents', [WorkerController::class, 'documents'])->name('documents');
    Route::post('/profile/availability', [WorkerController::class, 'toggleAvailability'])->name('profile.availability');

    // My Services (manage offered services, prices, availability)
    Route::get('/services', [MyServicesController::class, 'index'])->name('services.index');
    Route::post('/services', [MyServicesController::class, 'add'])->name('services.add');
    Route::put('/services/{service}', [MyServicesController::class, 'updatePrice'])->name('services.price');
    Route::patch('/services/{service}/toggle', [MyServicesController::class, 'toggle'])->name('services.toggle');
    Route::delete('/services/{service}', [MyServicesController::class, 'destroy'])->name('services.remove');

    // Dashboard API endpoints
    Route::get('/dashboard/data', [WorkerDashboardController::class, 'dashboard'])->name('dashboard.data');
    Route::patch('/jobs/{booking}/status', [WorkerDashboardController::class, 'updateJobStatus'])->name('jobs.status');
    Route::post('/jobs/{booking}/photo', [WorkerDashboardController::class, 'uploadPhoto'])->name('jobs.photo');
    Route::post('/jobs/{booking}/cancel', [WorkerDashboardController::class, 'cancelJob'])->name('jobs.cancel');
    Route::post('/jobs/{booking}/decline', [WorkerDashboardController::class, 'declineJob'])->name('jobs.decline');
    Route::post('/jobs/{booking}/reschedule', [WorkerDashboardController::class, 'rescheduleRequest'])->name('jobs.reschedule');
    Route::post('/jobs/{booking}/reschedule-respond', [WorkerDashboardController::class, 'respondReschedule'])->name('jobs.reschedule-respond');
    Route::post('/jobs/{booking}/confirm-complete', [WorkerDashboardController::class, 'confirmJobCompletion'])->name('jobs.confirm-complete');
    Route::get('/jobs/{booking}/details', [WorkerController::class, 'jobDetails'])->name('jobs.details');
    Route::post('/jobs/{booking}/start-timer', [WorkerDashboardController::class, 'startTimer'])->name('jobs.start-timer');
    Route::post('/jobs/{booking}/end-timer', [WorkerDashboardController::class, 'endTimer'])->name('jobs.end-timer');
    Route::post('/jobs/{booking}/request-scope-amendment', [WorkerDashboardController::class, 'requestScopeAmendment'])->name('jobs.request-scope-amendment');
    Route::post('/jobs/{booking}/suggest-team', [WorkerDashboardController::class, 'suggestTeam'])->name('jobs.suggest-team');
    Route::post('/jobs/{booking}/respond-peer-invite', [WorkerDashboardController::class, 'respondPeerInvitation'])->name('jobs.respond-peer-invite');
    Route::post('/jobs/{booking}/report', [WorkerDashboardController::class, 'reportClient'])->name('jobs.report');
    Route::post('/disputes/{dispute}/evidence', [WorkerDashboardController::class, 'uploadDisputeEvidence'])->name('disputes.evidence');
    Route::post('/jobs/{booking}/location-ping', [WorkerController::class, 'updateLiveLocation'])->name('jobs.location-ping');
    Route::put('/location', [WorkerDashboardController::class, 'updateLocation'])->name('location.update');

    Route::get('/testimonials', [TestimonialController::class, 'index'])->name('testimonials.index');
    Route::get('/testimonials/create', [TestimonialController::class, 'create'])->name('testimonials.create');
    Route::post('/testimonials', [TestimonialController::class, 'store'])->name('testimonials.store');
});

Route::get('/email/verify', function () {
    return view('auth.verify-email');
})->middleware(['auth', 'no-cache'])->name('verification.notice');

Route::get('/email/verify/{id}/{hash}', function (EmailVerificationRequest $request) {
    $request->fulfill();

    $role = $request->user()->role;

    return redirect($role === 'worker' ? route('worker.dashboard') : route('client.dashboard'))
        ->with('success', 'Email verified successfully!');
})->middleware(['auth', 'signed', 'no-cache'])->name('verification.verify');

Route::post('/email/verification-notification', function (Request $request) {
    try {
        $request->user()->sendEmailVerificationNotification();

        return back()->with('message', 'Verification link sent!');
    } catch (Throwable $e) {
        Log::error('Verification email resend failed: '.$e->getMessage());

        return back()->with('error', 'Could not send verification email at this time. Please try again in a few moments.');
    }
})->middleware(['auth', 'throttle:6,1', 'no-cache'])->name('verification.send');

Route::get('/about', [PageController::class, 'about'])->name('about');
Route::get('/contact', [PageController::class, 'contact'])->name('contact');
Route::post('/contact', function (Request $request) {
    $request->validate(['name' => 'required', 'email' => 'required|email', 'message' => 'required']);

    return redirect()->route('contact')->with('success', 'Thank you for your message! We will get back to you within 24 hours.');
});
Route::get('/privacy', [PageController::class, 'privacy'])->name('privacy');
Route::get('/terms', [PageController::class, 'terms'])->name('terms');
Route::get('/safety', [PageController::class, 'safety'])->name('safety');

// Admin Routes
Route::middleware(['auth', 'verified', 'admin', 'no-cache'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/dashboard/action-queue/export', [DashboardController::class, 'exportQueue'])->name('dashboard.export');

    // Users
    Route::get('/users', [UserController::class, 'index'])->name('users.index');
    Route::get('/users/{user}', [UserController::class, 'show'])->name('users.show');
    Route::post('/users/{user}/suspend', [UserController::class, 'suspend'])->name('users.suspend');
    Route::post('/users/{user}/reactivate', [UserController::class, 'reactivate'])->name('users.reactivate');

    // Workers
    Route::get('/workers', [AdminWorkerController::class, 'index'])->name('workers.index');

    // Verifications
    Route::get('/verification', [VerificationController::class, 'index'])->name('verification.index');
    Route::get('/verification/{verification}', [VerificationController::class, 'show'])->name('verification.show');
    Route::post('/verification/{verification}/approve', [VerificationController::class, 'approve'])->name('verification.approve');
    Route::post('/verification/{verification}/reject', [VerificationController::class, 'reject'])->name('verification.reject');

    // Client Identity Verifications
    Route::get('/client-verifications', [ClientVerificationController::class, 'index'])->name('client-verifications.index');
    Route::get('/client-verifications/{verification}', [ClientVerificationController::class, 'show'])->name('client-verifications.show');
    Route::post('/client-verifications/{verification}/approve', [ClientVerificationController::class, 'approve'])->name('client-verifications.approve');
    Route::post('/client-verifications/{verification}/reject', [ClientVerificationController::class, 'reject'])->name('client-verifications.reject');
    Route::post('/client-verifications/{verification}/request-resubmission', [ClientVerificationController::class, 'requestResubmission'])->name('client-verifications.request-resubmission');
    Route::get('/client-verifications/{verification}/document/{document}', [ClientVerificationController::class, 'document'])->name('client-verifications.document');

    // Service Categories
    Route::get('/service-categories', [ServiceCategoryController::class, 'index'])->name('service-categories.index');
    Route::get('/service-categories/create', [ServiceCategoryController::class, 'create'])->name('service-categories.create');
    Route::post('/service-categories', [ServiceCategoryController::class, 'store'])->name('service-categories.store');
    Route::get('/service-categories/{serviceCategory}/edit', [ServiceCategoryController::class, 'edit'])->name('service-categories.edit');
    Route::put('/service-categories/{serviceCategory}', [ServiceCategoryController::class, 'update'])->name('service-categories.update');
    Route::delete('/service-categories/{serviceCategory}', [ServiceCategoryController::class, 'destroy'])->name('service-categories.destroy');

    // Services
    Route::get('/services', [ServiceController::class, 'index'])->name('services.index');
    Route::get('/services/create', [ServiceController::class, 'create'])->name('services.create');
    Route::post('/services', [ServiceController::class, 'store'])->name('services.store');
    Route::get('/services/{service}/edit', [ServiceController::class, 'edit'])->name('services.edit');
    Route::put('/services/{service}', [ServiceController::class, 'update'])->name('services.update');
    Route::delete('/services/{service}', [ServiceController::class, 'destroy'])->name('services.destroy');
    Route::get('/services/{service}/extras', [ServiceController::class, 'extras'])->name('services.extras.index');
    Route::post('/services/{service}/extras', [ServiceController::class, 'storeExtra'])->name('services.extras.store');
    Route::put('/services/{service}/extras/{extra}', [ServiceController::class, 'updateExtra'])->name('services.extras.update');
    Route::delete('/services/{service}/extras/{extra}', [ServiceController::class, 'destroyExtra'])->name('services.extras.destroy');

    // Provider Services
    Route::get('/provider-services', [ProviderServiceController::class, 'index'])->name('provider-services.index');

    // Bookings
    Route::get('/bookings', [BookingController::class, 'index'])->name('bookings.index');
    Route::get('/bookings/{booking}', [BookingController::class, 'show'])->name('bookings.show');
    Route::post('/bookings/{booking}/cancel', [BookingController::class, 'cancel'])->name('bookings.cancel');

    // Disputes
    Route::get('/disputes', [DisputeController::class, 'index'])->name('disputes.index');
    Route::get('/disputes/{dispute}', [DisputeController::class, 'show'])->name('disputes.show');
    Route::put('/disputes/{dispute}', [DisputeController::class, 'update'])->name('disputes.update');

    // Reports
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/export', [ReportController::class, 'export'])->name('reports.export');
    Route::get('/reports/print', [ReportController::class, 'print'])->name('reports.print');

    // Testimonials
    Route::get('/testimonials', [AdminTestimonialController::class, 'index'])->name('testimonials.index');
    Route::get('/testimonials/{testimonial}', [AdminTestimonialController::class, 'show'])->name('testimonials.show');
});
