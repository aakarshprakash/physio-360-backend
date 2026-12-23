<?php

use App\Http\Controllers\Api\Patient\PortalAuthController;
use App\Http\Controllers\Api\Patient\PortalController;
use App\Http\Controllers\Api\Platform\PlatformController;
use App\Http\Controllers\Api\Platform\PlatformEmailController;
use App\Http\Controllers\Api\Platform\PlatformOrderController;
use App\Http\Controllers\Api\Platform\PlatformSubscriptionController;
use App\Http\Controllers\Api\Platform\PlatformSupportController;
use App\Http\Controllers\Api\PublicBillController;
use App\Http\Controllers\Api\PublicBookingController;
use App\Http\Controllers\Api\PublicEnquiryController;
use App\Http\Controllers\Api\Staff\AppointmentController;
use App\Http\Controllers\Api\Staff\AttendanceController;
use App\Http\Controllers\Api\Staff\AuthController;
use App\Http\Controllers\Api\Staff\BillShareController;
use App\Http\Controllers\Api\Staff\ClinicalController;
use App\Http\Controllers\Api\Staff\ClinicClosureController;
use App\Http\Controllers\Api\Staff\ClinicEmailController;
use App\Http\Controllers\Api\Staff\ConsultationController;
use App\Http\Controllers\Api\Staff\DocumentController;
use App\Http\Controllers\Api\Staff\EnquiryController;
use App\Http\Controllers\Api\Staff\ExerciseController;
use App\Http\Controllers\Api\Staff\InsurancePolicyController;
use App\Http\Controllers\Api\Staff\InvoiceController;
use App\Http\Controllers\Api\Staff\LeaveController;
use App\Http\Controllers\Api\Staff\MessageController;
use App\Http\Controllers\Api\Staff\OnlineBookingController;
use App\Http\Controllers\Api\Staff\PackageController;
use App\Http\Controllers\Api\Staff\PatientController;
use App\Http\Controllers\Api\Staff\PatientJourneyController;
use App\Http\Controllers\Api\Staff\PatientTimelineController;
use App\Http\Controllers\Api\Staff\PaymentReminderController;
use App\Http\Controllers\Api\Staff\PayrollController;
use App\Http\Controllers\Api\Staff\PrescriptionController;
use App\Http\Controllers\Api\Staff\ReceiptController;
use App\Http\Controllers\Api\Staff\ReportController;
use App\Http\Controllers\Api\Staff\SettingsController;
use App\Http\Controllers\Api\Staff\SetupGuideController;
use App\Http\Controllers\Api\Staff\StaffController;
use App\Http\Controllers\Api\Staff\SubscriptionController;
use App\Http\Controllers\Api\Staff\SupportController;
use App\Http\Controllers\Api\Staff\TreatmentPlanController;
use App\Http\Controllers\Api\WebhookController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Clinic staff (clinic portal SPA) — Sanctum cookie session, "web" guard
|--------------------------------------------------------------------------
*/
Route::prefix('auth')->group(function () {
    Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('token', [AuthController::class, 'token'])->middleware('throttle:login'); // mobile app
    Route::get('signup', [AuthController::class, 'signupStatus'])->middleware('throttle:api');
    Route::post('signup', [AuthController::class, 'signup'])->middleware('throttle:signup');
    Route::post('signup/verify', [AuthController::class, 'verifySignup'])->middleware('throttle:10,1');
    Route::post('forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:login');
    Route::post('reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:login');
});

Route::middleware(['auth:sanctum', 'tenant', 'subscription', 'throttle:api'])->group(function () {
    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::get('auth/me', [AuthController::class, 'me']);
    Route::put('auth/profile', [AuthController::class, 'updateProfile']);
    Route::put('auth/password', [AuthController::class, 'changePassword']);

    Route::get('dashboard', [ReportController::class, 'dashboard']);
    Route::get('setup-guide', [SetupGuideController::class, 'show']);
    Route::post('setup-guide', [SetupGuideController::class, 'update']);

    // Patients
    Route::apiResource('patients', PatientController::class);
    Route::post('patients/{patient}/erase', [PatientController::class, 'erase'])->withTrashed()->middleware('throttle:5,1'); // archived patients can be erased too
    Route::middleware('feature:patient_portal')->group(function () {
        Route::post('patients/{patient}/portal-invite', [PatientController::class, 'portalInvite']);
        Route::post('patients/{patient}/portal-disable', [PatientController::class, 'disablePortal']);
    });
    Route::get('patients/{patient}/notes', [ClinicalController::class, 'notes']);
    Route::post('patients/{patient}/notes', [ClinicalController::class, 'storeNote']);
    Route::get('patients/{patient}/assessments', [ClinicalController::class, 'assessments']);
    Route::post('patients/{patient}/assessments', [ClinicalController::class, 'storeAssessment']);
    Route::get('patients/{patient}/progress', [ClinicalController::class, 'progress']);
    Route::post('patients/{patient}/progress', [ClinicalController::class, 'storeProgress']);
    Route::get('patients/{patient}/treatment-plans', [TreatmentPlanController::class, 'forPatient']);
    Route::post('patients/{patient}/treatment-plans', [TreatmentPlanController::class, 'store']);
    Route::get('patients/{patient}/documents', [DocumentController::class, 'index']);
    Route::get('patients/{patient}/photo', [DocumentController::class, 'photo']);
    Route::post('patients/{patient}/photo', [DocumentController::class, 'uploadPhoto']);
    Route::delete('patients/{patient}/photo', [DocumentController::class, 'deletePhoto']);
    Route::post('patients/{patient}/documents', [DocumentController::class, 'store']);
    Route::get('patients/{patient}/consents', [DocumentController::class, 'consents']);
    Route::post('patients/{patient}/consents', [DocumentController::class, 'signConsent']);
    // Reads stay open after a downgrade so a clinic never loses sight of its records; only writes need the feature.
    Route::get('patients/{patient}/packages', [InvoiceController::class, 'patientPackages']);
    Route::get('patients/{patient}/insurance-policies', [InsurancePolicyController::class, 'index']);
    Route::middleware('feature:insurance')->group(function () {
        Route::post('patients/{patient}/insurance-policies', [InsurancePolicyController::class, 'store']);
        Route::put('patients/{patient}/insurance-policies/{policy}', [InsurancePolicyController::class, 'update']);
    });

    // Clinical records
    Route::put('notes/{note}', [ClinicalController::class, 'updateNote']);
    Route::delete('notes/{note}', [ClinicalController::class, 'destroyNote']);
    Route::post('notes/{note}/sign', [ClinicalController::class, 'signNote']);
    Route::post('notes/{note}/addenda', [ClinicalController::class, 'addAddendum']);
    Route::put('assessments/{assessment}', [ClinicalController::class, 'updateAssessment']);
    Route::post('assessments/{assessment}/sign', [ClinicalController::class, 'signAssessment']);
    Route::delete('progress/{entry}', [ClinicalController::class, 'destroyProgress']);
    Route::get('documents/{document}/download', [DocumentController::class, 'download']);
    Route::delete('documents/{document}', [DocumentController::class, 'destroy']);
    Route::get('consent-signatures/{signature}/image', [DocumentController::class, 'consentSignature']);

    // Treatment plans & exercises
    Route::get('treatment-plans', [TreatmentPlanController::class, 'index']);
    Route::get('treatment-plans/{plan}', [TreatmentPlanController::class, 'show']);
    Route::put('treatment-plans/{plan}', [TreatmentPlanController::class, 'update']);
    Route::post('treatment-plans/{plan}/exercises', [TreatmentPlanController::class, 'addExercise']);
    Route::put('treatment-plans/{plan}/exercises/{row}', [TreatmentPlanController::class, 'updateExercise']);
    Route::delete('treatment-plans/{plan}/exercises/{row}', [TreatmentPlanController::class, 'removeExercise']);
    Route::get('treatment-plans/{plan}/adherence', [TreatmentPlanController::class, 'adherence']);
    Route::get('treatment-plans/{plan}/pdf', [TreatmentPlanController::class, 'pdf']);
    Route::get('exercises', [ExerciseController::class, 'index']);
    // The basic library (Free) is the built-in exercises only: no custom exercises or video links.
    Route::post('exercises', [ExerciseController::class, 'store'])->middleware('feature:exercise_library,full');
    Route::put('exercises/{exercise}', [ExerciseController::class, 'update'])->middleware('feature:exercise_library,full');

    // Enquiries (leads)
    Route::get('enquiries', [EnquiryController::class, 'index']);
    Route::post('enquiries', [EnquiryController::class, 'store']);
    Route::get('enquiries/{enquiry}', [EnquiryController::class, 'show']);
    Route::put('enquiries/{enquiry}', [EnquiryController::class, 'update']);
    Route::post('enquiries/{enquiry}/activities', [EnquiryController::class, 'logActivity']);
    Route::post('enquiries/{enquiry}/status', [EnquiryController::class, 'transition']);
    Route::post('enquiries/{enquiry}/convert', [EnquiryController::class, 'convert']);

    // Scheduling
    Route::get('appointments', [AppointmentController::class, 'index']);
    Route::post('appointments', [AppointmentController::class, 'store']);
    Route::get('appointments/{appointment}', [AppointmentController::class, 'show']);
    Route::put('appointments/{appointment}', [AppointmentController::class, 'update']);
    Route::post('appointments/{appointment}/status', [AppointmentController::class, 'transition']);
    Route::post('appointments/{appointment}/invoice', [AppointmentController::class, 'invoice']);
    Route::get('availability', [AppointmentController::class, 'availability']);
    Route::get('calendar/resources', [AppointmentController::class, 'resources']);

    // Online booking inbox (public booking page / website / WhatsApp)
    Route::get('online-bookings', [OnlineBookingController::class, 'index']);
    Route::get('online-bookings/{booking}/matches', [OnlineBookingController::class, 'matches']);
    Route::post('online-bookings/{booking}/confirm', [OnlineBookingController::class, 'confirm']);
    Route::post('online-bookings/{booking}/decline', [OnlineBookingController::class, 'decline']);

    // Billing
    Route::get('invoices', [InvoiceController::class, 'index']);
    Route::post('invoices', [InvoiceController::class, 'store']);
    Route::get('invoices/{invoice}', [InvoiceController::class, 'show']);
    Route::put('invoices/{invoice}', [InvoiceController::class, 'update']);
    Route::delete('invoices/{invoice}', [InvoiceController::class, 'destroy']);
    Route::post('invoices/{invoice}/post', [InvoiceController::class, 'post']);
    Route::post('invoices/{invoice}/void', [InvoiceController::class, 'void']);
    Route::post('invoices/{invoice}/credit-notes', [InvoiceController::class, 'creditNote']);
    Route::post('invoices/{invoice}/payments', [InvoiceController::class, 'recordPayment']);
    Route::post('invoices/{invoice}/refunds', [InvoiceController::class, 'refund']);
    Route::put('invoices/{invoice}/claim', [InvoiceController::class, 'updateClaim']);
    Route::post('invoices/{invoice}/payment-link', [InvoiceController::class, 'paymentLink'])->middleware('feature:payment_links');
    Route::get('invoices/{invoice}/pdf', [InvoiceController::class, 'pdf']);
    Route::get('payments', [InvoiceController::class, 'payments']);
    Route::get('billing/uninvoiced-appointments', [InvoiceController::class, 'uninvoiced']);
    Route::post('packages/{package}/adjust', [InvoiceController::class, 'adjustPackage'])->middleware('feature:packages');

    Route::get('payments/{payment}/receipt', ReceiptController::class);
    Route::get('packages', [PackageController::class, 'index']);

    // Consultations, prescriptions & timeline
    Route::get('consultations', [ConsultationController::class, 'index']);
    Route::get('prescriptions', [PrescriptionController::class, 'index']);
    Route::get('prescriptions/{prescription}', [PrescriptionController::class, 'show']);
    Route::put('prescriptions/{prescription}', [PrescriptionController::class, 'update']);
    Route::get('prescriptions/{prescription}/pdf', [PrescriptionController::class, 'pdf']);
    Route::get('patients/{patient}/prescriptions', [PrescriptionController::class, 'forPatient']);
    Route::post('patients/{patient}/prescriptions', [PrescriptionController::class, 'store']);
    Route::get('patients/{patient}/timeline', PatientTimelineController::class);
    Route::get('patients/{patient}/journey', PatientJourneyController::class);

    // The clinic's own SYSNAC plan (stays writable when the clinic is read-only, so it can renew)
    Route::get('subscription', [SubscriptionController::class, 'show']);
    Route::post('subscription/quote', [SubscriptionController::class, 'quote']);
    Route::post('subscription/orders', [SubscriptionController::class, 'order'])->middleware('throttle:support');
    Route::post('subscription/orders/{order}/refresh', [SubscriptionController::class, 'refresh']);
    Route::post('subscription/orders/{order}/cancel', [SubscriptionController::class, 'cancel']);
    Route::get('treatment-options', [ClinicalController::class, 'treatmentOptions']);

    // Messaging & payment reminders
    Route::get('messages', [MessageController::class, 'index']);
    Route::middleware('feature:messaging')->group(function () {
        Route::post('messages', [MessageController::class, 'store'])->middleware('throttle:messaging');
        Route::post('messages/preview', [MessageController::class, 'preview']);
        Route::get('message-templates', [MessageController::class, 'templates']);
        Route::post('message-templates', [MessageController::class, 'storeTemplate']);
        Route::put('message-templates/{template}', [MessageController::class, 'updateTemplate']);
        Route::get('payment-reminders', [PaymentReminderController::class, 'index']);
        Route::post('payment-reminders', [PaymentReminderController::class, 'send'])->middleware('throttle:messaging');
    });
    // Every plan can prepare a share link; BillShareController sends it automatically only with messaging.
    Route::post('invoices/{invoice}/share', [BillShareController::class, 'invoice'])->middleware('throttle:messaging');
    Route::post('payments/{payment}/share', [BillShareController::class, 'receipt'])->middleware('throttle:messaging');

    // Staff self-service & HR
    // HR & Payroll is an add-on (or part of a custom plan).
    Route::middleware('feature:hr_payroll')->group(function () {
        Route::get('attendance/today', [AttendanceController::class, 'today']);
        Route::post('attendance/check-in', [AttendanceController::class, 'checkIn']);
        Route::post('attendance/check-out', [AttendanceController::class, 'checkOut']);
        Route::get('attendance', [AttendanceController::class, 'register']);
        Route::post('attendance', [AttendanceController::class, 'store']);
        Route::get('leave-requests', [LeaveController::class, 'index']);
        Route::post('leave-requests', [LeaveController::class, 'store']);
        Route::post('leave-requests/{leaveRequest}/approve', [LeaveController::class, 'approve']);
        Route::post('leave-requests/{leaveRequest}/reject', [LeaveController::class, 'reject']);
        Route::post('leave-requests/{leaveRequest}/cancel', [LeaveController::class, 'cancel']);
        Route::get('leave-balances', [LeaveController::class, 'balances']);
        Route::get('leave-types', [LeaveController::class, 'types']);
        Route::post('leave-types', [LeaveController::class, 'storeType']);
        Route::put('leave-types/{leaveType}', [LeaveController::class, 'updateType']);
        Route::get('payroll/runs', [PayrollController::class, 'runs']);
        Route::post('payroll/runs', [PayrollController::class, 'storeRun']);
        Route::get('payroll/runs/{run}', [PayrollController::class, 'showRun']);
        Route::delete('payroll/runs/{run}', [PayrollController::class, 'destroyRun']);
        Route::post('payroll/runs/{run}/recalculate', [PayrollController::class, 'recalculate']);
        Route::post('payroll/runs/{run}/finalize', [PayrollController::class, 'finalize']);
        Route::post('payroll/runs/{run}/mark-paid', [PayrollController::class, 'markPaid']);
        Route::put('payslips/{payslip}', [PayrollController::class, 'updatePayslip']);
        Route::get('payslips/{payslip}/pdf', [PayrollController::class, 'payslipPdf']);
        Route::get('payroll/my-payslips', [PayrollController::class, 'myPayslips']);
        Route::get('payroll/salaries', [PayrollController::class, 'salaries']);
        Route::put('payroll/salaries/{user}', [PayrollController::class, 'updateSalary']);
    });

    // Help & support
    Route::get('support/tickets', [SupportController::class, 'index']);
    Route::post('support/tickets', [SupportController::class, 'store'])->middleware('throttle:support');
    Route::get('support/tickets/{ticket}', [SupportController::class, 'show']);
    Route::post('support/tickets/{ticket}/messages', [SupportController::class, 'reply'])->middleware('throttle:support');
    Route::post('support/tickets/{ticket}/status', [SupportController::class, 'status']);

    // Reports
    Route::get('reports/summary', [ReportController::class, 'summary']);
    Route::get('reports/export', [ReportController::class, 'exportSummary'])->middleware('feature:advanced_reports');
    // Free has no exports; Starter's "limited" exports are these two lists, and the report export is Growth and up.
    // A read-only clinic, or one waiting to close, can always export these two lists.
    Route::get('exports/patients', [ReportController::class, 'exportPatients'])->middleware('feature:data_exports,leaving');
    Route::get('exports/invoices', [ReportController::class, 'exportInvoices'])->middleware('feature:data_exports,leaving');
    Route::get('feedback', [ReportController::class, 'feedback']);
    Route::get('audit-logs', [ReportController::class, 'audit']);

    // Team & settings
    Route::get('staff', [StaffController::class, 'index']);
    Route::post('staff', [StaffController::class, 'store']);
    Route::get('staff/summary', [StaffController::class, 'summary']);
    Route::get('staff/roles', [StaffController::class, 'roles']);
    Route::get('staff/{user}', [StaffController::class, 'show'])->whereNumber('user');
    Route::put('staff/{user}', [StaffController::class, 'update']);
    Route::post('staff/{user}/password', [StaffController::class, 'resetPassword']);
    Route::post('staff/{user}/sign-out', [StaffController::class, 'revokeSessions']);
    Route::get('staff/{user}/working-hours', [StaffController::class, 'workingHours']);
    Route::put('staff/{user}/working-hours', [StaffController::class, 'updateWorkingHours']);

    Route::prefix('settings')->group(function () {
        Route::get('clinic', [SettingsController::class, 'clinic']);
        Route::put('clinic', [SettingsController::class, 'updateClinic']);
        Route::post('clinic/logo', [SettingsController::class, 'uploadLogo']);
        Route::get('clinic/closure', [ClinicClosureController::class, 'show']);
        Route::post('clinic/closure', [ClinicClosureController::class, 'store'])->middleware('throttle:5,1');
        Route::delete('clinic/closure', [ClinicClosureController::class, 'destroy']);
        // Every plan, Free included.
        Route::get('email', [ClinicEmailController::class, 'show']);
        Route::put('email', [ClinicEmailController::class, 'update'])->middleware('throttle:10,1');
        Route::delete('email', [ClinicEmailController::class, 'destroy']);
        Route::post('email/test', [ClinicEmailController::class, 'test'])->middleware('throttle:5,1');
        Route::get('booking-qr', [SettingsController::class, 'bookingQr']);
        Route::delete('clinic/logo', [SettingsController::class, 'deleteLogo']);
        Route::get('branches', [SettingsController::class, 'branches']);
        Route::post('branches', [SettingsController::class, 'storeBranch']);
        Route::put('branches/{branch}', [SettingsController::class, 'updateBranch']);
        Route::get('rooms', [SettingsController::class, 'rooms']);
        Route::post('rooms', [SettingsController::class, 'storeRoom']);
        Route::put('rooms/{room}', [SettingsController::class, 'updateRoom']);
        Route::get('services', [SettingsController::class, 'services']);
        Route::post('services', [SettingsController::class, 'storeService']);
        Route::put('services/{service}', [SettingsController::class, 'updateService']);
        Route::get('package-plans', [SettingsController::class, 'packagePlans']);
        Route::get('insurance-payers', [SettingsController::class, 'payers']);
        Route::middleware('feature:packages')->group(function () {
            Route::post('package-plans', [SettingsController::class, 'storePackagePlan']);
            Route::put('package-plans/{plan}', [SettingsController::class, 'updatePackagePlan']);
        });
        Route::middleware('feature:insurance')->group(function () {
            Route::post('insurance-payers', [SettingsController::class, 'storePayer']);
            Route::put('insurance-payers/{payer}', [SettingsController::class, 'updatePayer']);
        });
        Route::get('consent-templates', [SettingsController::class, 'consentTemplates']);
        // Basic digital consent (Free) uses the default template as provided.
        Route::post('consent-templates', [SettingsController::class, 'storeConsentTemplate'])->middleware('feature:digital_consent,full');
        Route::put('consent-templates/{template}', [SettingsController::class, 'updateConsentTemplate'])->middleware('feature:digital_consent,full');
    });
});

/*
|--------------------------------------------------------------------------
| Patient app (PWA) — "patient" guard
|--------------------------------------------------------------------------
*/
Route::prefix('patient')->group(function () {
    Route::get('clinics/{slug}', [PortalAuthController::class, 'clinic'])->middleware('throttle:login');
    Route::post('auth/login', [PortalAuthController::class, 'login'])->middleware('throttle:login');
    Route::post('auth/activate', [PortalAuthController::class, 'activate'])->middleware('throttle:login');
    Route::post('auth/forgot', [PortalAuthController::class, 'forgot'])->middleware('throttle:portal-reset');
    Route::post('auth/reset', [PortalAuthController::class, 'reset'])->middleware('throttle:portal-reset');

    Route::middleware(['auth:patient', 'tenant:patient', 'subscription', 'feature:patient_portal', 'throttle:api'])->group(function () {
        Route::post('auth/logout', [PortalAuthController::class, 'logout']);
        Route::get('me', [PortalController::class, 'me']);
        Route::get('catalog', [PortalController::class, 'catalog']);
        Route::get('availability', [PortalController::class, 'availability']);
        Route::get('appointments', [PortalController::class, 'appointments']);
        Route::post('appointments', [PortalController::class, 'book'])->middleware('throttle:portal-booking');
        Route::post('appointments/{appointment}/cancel', [PortalController::class, 'cancel']);
        Route::get('treatment-plans', [PortalController::class, 'treatmentPlans']);
        Route::get('treatment-plans/{plan}/pdf', [PortalController::class, 'exerciseProgramPdf']);
        Route::post('exercise-logs', [PortalController::class, 'logExercise']);
        Route::get('progress', [PortalController::class, 'progress']);
        Route::post('progress', [PortalController::class, 'reportPain']);
        Route::get('invoices', [PortalController::class, 'invoices']);
        Route::get('invoices/{invoice}/pdf', [PortalController::class, 'invoicePdf']);
        Route::post('invoices/{invoice}/pay', [PortalController::class, 'payInvoice'])->middleware('feature:payment_links');
        Route::get('consents', [PortalController::class, 'consents']);
        Route::post('consents/{template}/sign', [PortalController::class, 'signConsent']);
        Route::post('feedback', [PortalController::class, 'feedback']);
    });
});

/*
|--------------------------------------------------------------------------
| SYSNAC console — "platform" guard, no tenant context
|--------------------------------------------------------------------------
*/
Route::prefix('platform')->group(function () {
    Route::post('auth/login', [PlatformController::class, 'login'])->middleware('throttle:login');
    Route::post('auth/two-factor', [PlatformController::class, 'twoFactor'])->middleware('throttle:10,1');

    Route::middleware(['auth:platform', 'throttle:api'])->group(function () {
        Route::post('auth/logout', [PlatformController::class, 'logout']);
        Route::get('auth/me', [PlatformController::class, 'me']);
        Route::get('metrics', [PlatformController::class, 'metrics']);
        Route::get('currencies', [PlatformController::class, 'currencies']);
        Route::get('tenants', [PlatformController::class, 'tenants']);
        Route::post('tenants', [PlatformController::class, 'createTenant']);
        Route::get('tenants/{tenant}', [PlatformController::class, 'showTenant']);
        Route::put('tenants/{tenant}', [PlatformController::class, 'updateTenant']);
        Route::get('plans', [PlatformSubscriptionController::class, 'plans']);
        Route::post('plans', [PlatformSubscriptionController::class, 'storePlan']);
        Route::put('plans/{plan}', [PlatformSubscriptionController::class, 'updatePlan']);
        Route::get('addons', [PlatformSubscriptionController::class, 'addons']);
        Route::put('addons/{addon}', [PlatformSubscriptionController::class, 'updateAddon'])->whereNumber('addon');
        Route::get('tenants/{tenant}/billing', [PlatformSubscriptionController::class, 'billing']);
        Route::post('tenants/{tenant}/subscription', [PlatformSubscriptionController::class, 'subscribe']);
        Route::post('tenants/{tenant}/subscription/renew', [PlatformSubscriptionController::class, 'renew']);
        Route::post('tenants/{tenant}/payments', [PlatformSubscriptionController::class, 'storePayment']);
        Route::post('payments/{payment}/void', [PlatformSubscriptionController::class, 'voidPayment'])->whereNumber('payment');
        Route::get('orders', [PlatformOrderController::class, 'index']);
        Route::post('orders/{order}/approve', [PlatformOrderController::class, 'approve'])->whereNumber('order');
        Route::post('orders/{order}/reject', [PlatformOrderController::class, 'reject'])->whereNumber('order');
        Route::get('payment-details', [PlatformOrderController::class, 'paymentDetails']);
        Route::put('payment-details', [PlatformOrderController::class, 'updatePaymentDetails']);
        Route::put('signup', [PlatformController::class, 'updateSignup']);
        Route::get('email', [PlatformEmailController::class, 'show']);
        Route::put('email', [PlatformEmailController::class, 'update']);
        Route::delete('email', [PlatformEmailController::class, 'destroy']);
        Route::post('email/test', [PlatformEmailController::class, 'test'])->middleware('throttle:5,1');
        Route::get('audit-logs', [PlatformController::class, 'audit']);
        Route::get('support/tickets', [PlatformSupportController::class, 'index']);
        Route::get('support/tickets/{ticket}', [PlatformSupportController::class, 'show'])->whereNumber('ticket');
        Route::post('support/tickets/{ticket}/messages', [PlatformSupportController::class, 'reply'])->whereNumber('ticket');
        Route::post('support/tickets/{ticket}/status', [PlatformSupportController::class, 'status'])->whereNumber('ticket');
    });
});

// Website "request a callback" form for each clinic.
Route::post('public/clinics/{slug}/enquiries', [PublicEnquiryController::class, 'store'])->middleware('throttle:public-enquiry');

// Public booking page (shareable link, website embed, WhatsApp) and clinic logo.
Route::prefix('public/clinics/{slug}')->group(function () {
    Route::get('booking', [PublicBookingController::class, 'show'])->middleware('throttle:public-booking-read');
    Route::get('booking/slots', [PublicBookingController::class, 'slots'])->middleware('throttle:public-booking-read');
    Route::post('booking', [PublicBookingController::class, 'store'])->middleware('throttle:public-booking');
    Route::get('logo', [PublicBookingController::class, 'logo'])->middleware('throttle:public-booking-read');

    // Bill and receipt links sent to the patient (BillShareController); signed and expiring.
    Route::middleware(['signed:relative', 'throttle:public-booking-read'])->group(function () {
        Route::get('invoices/{id}/pdf', [PublicBillController::class, 'invoice'])->whereNumber('id')->name('public.invoices.pdf');
        Route::get('receipts/{id}/pdf', [PublicBillController::class, 'receipt'])->whereNumber('id')->name('public.receipts.pdf');
    });
});

Route::post('webhooks/razorpay/{slug}', [WebhookController::class, 'razorpay'])->middleware('throttle:webhooks');
Route::post('webhooks/sysnac-razorpay', [WebhookController::class, 'subscription'])->middleware('throttle:webhooks');
Route::post('webhooks/upi-gateway', [WebhookController::class, 'upiGateway'])->middleware('throttle:webhooks');
