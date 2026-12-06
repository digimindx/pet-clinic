<?php
declare(strict_types=1);

use Clinic\Controllers\AppearanceController;
use Clinic\Controllers\AppointmentsController;
use Clinic\Controllers\AuthController;
use Clinic\Controllers\ClientsController;
use Clinic\Controllers\DashboardController;
use Clinic\Controllers\FollowUpsController;
use Clinic\Controllers\NotificationsController;
use Clinic\Controllers\RolesController;
use Clinic\Controllers\SettingsController;
use Clinic\Controllers\UsersController;
use Clinic\Controllers\VisitFilesController;
use Clinic\Controllers\VisitsController;
use Clinic\Core\Router;

/**
 * THE ROUTE TABLE. One line per page: method, path, [Controller, action], then who may call it.
 * A route with no ->public() / ->authenticated() / ->perm() is denied (default deny).
 *
 *   ->public()                 anyone, no login
 *   ->authenticated()          any logged-in user
 *   ->perm('a.b', 'c.d')       logged in AND holds at least one of these permissions
 *   ->validate([...], '/x')    input rules; on failure redirect to '/x' (default: same path) with messages.
 *                              In that redirect {id} is replaced by the id from the URL, so an edit form
 *                              gets its own errors back.
 *   ->rate('login', 20, 300)   extra per-IP limit for POSTs on this route: bucket, max, seconds
 */
return static function (Router $r): void {
    // Client form rules. Character class allows +, digits, spaces, brackets and dashes while typing;
    // ClientsController::phone() then stores it as plain digits.
    $ownerRules = [
        'full_name' => ['required', 'string', 'max:255'],
        'phone_mobile' => ['required', 'string', 'max:20', 'regex:/^\+?[0-9][0-9 ()\-]{6,19}$/'],
        'phone_alt' => ['string', 'max:20', 'regex:/^\+?[0-9][0-9 ()\-]{6,19}$/'],
        'email' => ['email', 'max:255'],
        'address' => ['string', 'max:1000'],
        'notes' => ['string', 'max:2000'],
    ];
    $animalRules = [
        'name' => ['required', 'string', 'max:100'],
        'species_id' => ['required', 'int'],
        'breed_id' => ['int'],
        'breed_text' => ['string', 'max:100'],
        'sex' => ['required', 'in:male,female,unknown'],
        'color' => ['string', 'max:60'],
        'coat_type_id' => ['int'],
        'birth_date' => ['string', 'max:10', 'regex:/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/'],
        'birth_date_approx' => ['in:1'],
        'microchip_no' => ['string', 'max:20', 'regex:/^[0-9A-Za-z]{6,20}$/'],
        'microchip_registry_id' => ['int'],
        'temperament' => ['string', 'max:100'],
        'neutered' => ['in:1'],
        'deceased_on' => ['string', 'max:10', 'regex:/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/'],
        'notes' => ['string', 'max:2000'],
    ];

    // --- session
    $r->get('/login', [AuthController::class, 'showLogin'])->public()->name('login');
    $r->post('/login', [AuthController::class, 'login'])->public()
        ->validate(['username' => ['required', 'string', 'max:64'], 'password' => ['required', 'raw', 'max:1024']], '/login')
        ->rate('login', 20, 300);
    $r->post('/logout', [AuthController::class, 'logout'])->authenticated();
    $r->get('/password/change', [AuthController::class, 'showChangePassword'])->authenticated();
    $r->post('/password/change', [AuthController::class, 'changePassword'])->authenticated()
        ->validate([
            'current_password' => ['required', 'raw', 'max:1024'],
            'new_password' => ['required', 'raw', 'min:12', 'max:1024'],
            'new_password_confirm' => ['required', 'raw', 'same:new_password'],
        ], '/password/change');

    // --- home
    $r->get('/', [DashboardController::class, 'index'])->authenticated()->name('dashboard');

    // --- العملاء والحيوانات
    $r->get('/clients', [ClientsController::class, 'index'])->perm('owner.read', 'patient.read')
        ->validate(['q' => ['string', 'max:100'], 'page' => ['int'], 'status' => ['in:active,inactive,all']], '/clients');
    $r->get('/clients/new', [ClientsController::class, 'create'])->perm('owner.write');
    $r->post('/clients', [ClientsController::class, 'store'])->perm('owner.write')
        ->validate($ownerRules, '/clients/new')->rate('clients', 60, 300);
    $r->get('/clients/export', [ClientsController::class, 'export'])->perm('owner.read', 'patient.read')
        ->validate(['q' => ['string', 'max:100'], 'status' => ['in:active,inactive,all']], '/clients');
    $r->get('/clients/{id:int}', [ClientsController::class, 'show'])->perm('owner.read', 'patient.read');
    $r->get('/clients/{id:int}/edit', [ClientsController::class, 'edit'])->perm('owner.write');
    $r->post('/clients/{id:int}', [ClientsController::class, 'update'])->perm('owner.write')
        ->validate($ownerRules, '/clients/{id}/edit')->rate('clients', 60, 300);
    $r->post('/clients/{id:int}/status', [ClientsController::class, 'setStatus'])->perm('owner.write')
        ->validate(['status' => ['required', 'in:active,inactive']], '/clients/{id}')->rate('clients', 60, 300);
    $r->get('/clients/{id:int}/animals/new', [ClientsController::class, 'newAnimal'])->perm('patient.write');
    $r->post('/clients/{id:int}/animals', [ClientsController::class, 'storeAnimal'])->perm('patient.write')
        ->validate($animalRules, '/clients/{id}/animals/new')->rate('patients', 60, 300);
    $r->get('/animals/{id:int}/edit', [ClientsController::class, 'editAnimal'])->perm('patient.write');
    $r->post('/animals/{id:int}', [ClientsController::class, 'updateAnimal'])->perm('patient.write')
        ->validate($animalRules, '/animals/{id}/edit')->rate('patients', 60, 300);

    // --- المواعيد: شاشة الاستقبال. مفيش أي بيانات طبية هنا، فالصلاحية appointment.write تتدي للاستقبال بأمان.
    $r->get('/appointments', [AppointmentsController::class, 'index'])->perm('appointment.read')
        ->validate(['date' => ['string', 'max:10'], 'show' => ['string', 'max:10']], '/appointments');
    $r->get('/appointments/new', [AppointmentsController::class, 'create'])->perm('appointment.write')
        ->validate(['owner_id' => ['int'], 'patient_id' => ['int'], 'date' => ['string', 'max:10'], 'q' => ['string', 'max:100']], '/appointments');
    // الـ type-ahead بتاع فورم الحجز: اسم العميل/الموبايل بس، وحيوانات العميل المختار. مفيش أي بيانات طبية هنا.
    $r->get('/appointments/clients', [AppointmentsController::class, 'lookupClients'])->perm('appointment.write')
        ->validate(['q' => ['string', 'max:100']], '/appointments');
    $r->get('/appointments/animals', [AppointmentsController::class, 'lookupAnimals'])->perm('appointment.write')
        ->validate(['owner_id' => ['int']], '/appointments');
    $r->post('/appointments', [AppointmentsController::class, 'store'])->perm('appointment.write')
        ->validate([
            'owner_id' => ['required', 'int'],
            'patient_id' => ['int'],
            'vet_user_id' => ['required', 'int'],
            'date' => ['required', 'string', 'max:10', 'regex:/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/'],
            'time' => ['string', 'max:5'],
            'time_h' => ['int'],
            'time_m' => ['int'],
            'time_ap' => ['in:am,pm'],
            'duration_min' => ['int'],
            'reason' => ['string', 'max:255'],
        ], '/appointments/new')->rate('appointments', 60, 300);
    $r->get('/appointments/{id:int}/edit', [AppointmentsController::class, 'edit'])->perm('appointment.write');
    $r->post('/appointments/{id:int}', [AppointmentsController::class, 'update'])->perm('appointment.write')
        ->validate([
            'vet_user_id' => ['required', 'int'],
            'date' => ['required', 'string', 'max:10', 'regex:/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/'],
            'time' => ['string', 'max:5'],
            'time_h' => ['int'],
            'time_m' => ['int'],
            'time_ap' => ['in:am,pm'],
            'duration_min' => ['int'],
            'reason' => ['string', 'max:255'],
        ], '/appointments')->rate('appointments', 60, 300);
    $r->post('/appointments/{id:int}/status', [AppointmentsController::class, 'setStatus'])->perm('appointment.write')
        ->validate(['status' => ['required', 'in:booked,arrived,done,cancelled,no_show']], '/appointments')
        ->rate('appointments', 60, 300);

    // --- الفحوصات: wizard بخطوات (كل خطوة شاشة)، والنص الطبي بيتقرا بـ visit.read_clinical
    $r->get('/visits/new', [VisitsController::class, 'start'])->perm('visit.write')
        ->validate(['appointment_id' => ['int']], '/appointments');
    $r->get('/visits/{id:int}/wizard/{step:int}', [VisitsController::class, 'wizard'])->perm('visit.write');
    $r->post('/visits/{id:int}/wizard/{step:int}', [VisitsController::class, 'step'])->perm('visit.write')
        ->validate([
            'weight_g' => ['string', 'max:7'], 'temp_c' => ['string', 'max:4'],
            'heart_rate' => ['string', 'max:3'], 'resp_rate' => ['string', 'max:3'],
            'mucous' => ['string', 'max:30'], 'crt' => ['string', 'max:30'], 'hydration' => ['string', 'max:30'],
            'bcs' => ['string', 'max:1'], 'pain' => ['string', 'max:2'],
            'complaint' => ['string', 'max:2000'], 'exam' => ['string', 'max:4000'],
            'diagnosis' => ['string', 'max:2000'], 'treatment' => ['string', 'max:4000'],
            'notes' => ['string', 'max:2000'], 'follow_up_on' => ['string', 'max:10'],
        ], '/visits/{id}/wizard/{step}')
        ->rate('visits', 240, 300);
    // الحفظ التلقائي: نفس الخطوة، من غير تحقق ومن غير انتقال
    $r->post('/visits/{id:int}/wizard/{step:int}/autosave', [VisitsController::class, 'autosave'])->perm('visit.write')
        ->validate([
            'weight_g' => ['string', 'max:7'], 'temp_c' => ['string', 'max:4'],
            'heart_rate' => ['string', 'max:3'], 'resp_rate' => ['string', 'max:3'],
            'mucous' => ['string', 'max:30'], 'crt' => ['string', 'max:30'], 'hydration' => ['string', 'max:30'],
            'bcs' => ['string', 'max:1'], 'pain' => ['string', 'max:2'],
            'complaint' => ['string', 'max:2000'], 'exam' => ['string', 'max:4000'],
            'diagnosis' => ['string', 'max:2000'], 'treatment' => ['string', 'max:4000'],
            'notes' => ['string', 'max:2000'], 'follow_up_on' => ['string', 'max:10'],
        ], '/visits/{id}/wizard/{step}')
        ->rate('visits_autosave', 600, 300);
    $r->get('/visits/{id:int}', [VisitsController::class, 'show'])->perm('visit.read');
    $r->get('/visits/{id:int}/edit', [VisitsController::class, 'edit'])->perm('visit.write');
    $r->post('/visits/{id:int}/close', [VisitsController::class, 'close'])->perm('visit.close')
        ->rate('visits', 60, 300);
    $r->post('/visits/{id:int}/addenda', [VisitsController::class, 'addendum'])->perm('visit.close')
        ->validate(['note' => ['required', 'string', 'max:4000']], '/visits/{id}')
        ->rate('visits', 60, 300);
    $r->get('/visits/{id:int}/prescription', [VisitsController::class, 'prescription'])->perm('visit.read');

    // --- مرفقات الفحص: JPG/PNG/PDF، 10 ميجا، مشفرة في storage/attachments بره الـ web root
    $r->post('/visits/{id:int}/attachments', [VisitFilesController::class, 'upload'])->perm('visit.write')
        ->rate('visitfiles', 60, 300);
    $r->get('/visits/{id:int}/attachments/{aid:int}', [VisitFilesController::class, 'download'])->perm('visit.read');
    $r->post('/visits/{id:int}/attachments/{aid:int}/delete', [VisitFilesController::class, 'remove'])
        ->perm('visit.write')->rate('visitfiles', 60, 300);

    // --- متابعة التطعيمات: من يستحق تطعيم خلال نافذة الإعدادات أو فات، وتسجيل نتيجة التواصل
    $r->get('/follow-ups/vaccinations', [FollowUpsController::class, 'index'])->perm('patient.read', 'vaccination.write')
        ->validate(['q' => ['string', 'max:100'], 'filter' => ['in:all,overdue,soon,pending,contacted']], '/follow-ups/vaccinations');
    $r->post('/follow-ups/vaccinations/contact', [FollowUpsController::class, 'contact'])->perm('vaccination.write')
        ->validate([
            'patient_id' => ['required', 'int'],
            'vaccine' => ['required', 'string', 'max:150'],
            'outcome' => ['required', 'in:booked,refused,no_answer'],
            'note' => ['string', 'max:500'],
        ], '/follow-ups/vaccinations')->rate('followups', 120, 300);

    // --- الإعدادات: أرقام العيادة (settings.manage للمالك فقط، مش للمدير)
    // --- المظهر والتنبيهات: لكل مستخدم على حسابه، من غير أي صلاحية إضافية
    $r->post('/theme', [AppearanceController::class, 'saveTheme'])->authenticated()->rate('theme', 60, 300);
    $r->post('/notifications/read', [NotificationsController::class, 'read'])->authenticated()->rate('notify', 120, 300);
    $r->get('/logo', [AppearanceController::class, 'logo'])->authenticated();

    // --- لون العيادة وشعارها: من إعدادات المالك بس (settings.manage)، مفيش دور تاني بيشوفهم
    $r->post('/settings/accent', [AppearanceController::class, 'saveAccent'])->perm('settings.manage')->rate('settings', 30, 300);
    $r->post('/settings/logo', [AppearanceController::class, 'saveLogo'])->perm('settings.manage')->rate('settings', 30, 300);

    $r->get('/settings', [SettingsController::class, 'show'])->perm('settings.manage');
    $r->post('/settings', [SettingsController::class, 'save'])->perm('settings.manage')
        ->validate(['vaccination_due_days' => ['required', 'int']], '/settings')->rate('settings', 30, 300);

    // --- الإدارة: المستخدمون والأدوار (permission user.manage, the same one a manager could get later)
    $newUserRules = [
        'username' => ['required', 'string', 'min:3', 'max:64', 'regex:/^[a-z0-9._-]+$/i'],
        'display_name' => ['required', 'string', 'max:100'],
        'email' => ['email', 'max:255'],
        'role_id' => ['required', 'int'],
        'password' => ['required', 'raw', 'min:12', 'max:1024'],
        'password_confirm' => ['required', 'raw', 'same:password'],
    ];
    $userRules = [
        'display_name' => ['required', 'string', 'max:100'],
        'email' => ['email', 'max:255'],
        'role_id' => ['required', 'int'],
        'active' => ['in:1'],
    ];
    $passwordRules = [
        'password' => ['required', 'raw', 'min:12', 'max:1024'],
        'password_confirm' => ['required', 'raw', 'same:password'],
    ];

    $r->get('/settings/users', [UsersController::class, 'index'])->perm('user.manage');
    $r->get('/settings/users/new', [UsersController::class, 'create'])->perm('user.manage');
    $r->post('/settings/users', [UsersController::class, 'store'])->perm('user.manage')
        ->validate($newUserRules, '/settings/users/new')->rate('users', 30, 300);
    $r->get('/settings/users/{id:int}', [UsersController::class, 'edit'])->perm('user.manage');
    $r->post('/settings/users/{id:int}', [UsersController::class, 'update'])->perm('user.manage')
        ->validate($userRules, '/settings/users/{id}')->rate('users', 30, 300);
    $r->post('/settings/users/{id:int}/password', [UsersController::class, 'resetPassword'])->perm('user.manage')
        ->validate($passwordRules, '/settings/users/{id}')->rate('users', 30, 300);
    $r->get('/settings/roles', [RolesController::class, 'index'])->perm('user.manage')
        ->validate(['role' => ['int']], '/settings/roles');
    $r->post('/settings/roles', [RolesController::class, 'save'])->perm('user.manage')
        ->validate(['role_id' => ['required', 'int']], '/settings/roles')->rate('users', 30, 300);
};
