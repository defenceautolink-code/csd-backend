<?php

use App\Http\Controllers\AppVersionController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\BrandController;
use App\Http\Controllers\CallRecordingController;
use App\Http\Controllers\FollowUpController;
use App\Http\Controllers\LeadAssignmentHistoryController;
use App\Http\Controllers\LeadController;
use App\Http\Controllers\LeadSourceController;
use App\Http\Controllers\LeadStatusController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\TokenBillingController;
use App\Http\Controllers\DealController;
use App\Http\Controllers\DealPaymentController;
use App\Http\Controllers\DiscountApprovalController;
use App\Http\Controllers\ExpenseCategoryController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\InsuranceController;
use App\Http\Controllers\InsuranceCompanyController;
use App\Http\Controllers\KmLogController;
use App\Http\Controllers\SalesExecutiveLeadController;
use App\Http\Controllers\QuotationController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VehicleModelController;
use App\Http\Controllers\VehiclePriceMasterController;
use App\Http\Controllers\VehicleVariantController;
use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\CrmPageController;
use App\Http\Controllers\ContactInquiryController;
use App\Http\Controllers\VisitorController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| 1. PUBLIC AUTHENTICATION APIS (No Token Required)
|--------------------------------------------------------------------------
| These endpoints are accessible without authentication for login and
| password recovery purposes.
*/
Route::post('/auth/login', [AuthController::class, 'login']);
Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword']);
Route::post('/auth/verify-otp', [AuthController::class, 'verifyOtp']);
Route::post('/auth/reset-password', [AuthController::class, 'resetPassword']);

// Public Mobile App Force Update Version & Maintenance Check (No Auth)
Route::get('/app-version', [AppVersionController::class, 'publicLatest']);
Route::get('/app-maintenance', [AppVersionController::class, 'getMaintenance']);

// Expense attachment preview/download (opens directly in browser tab)
Route::get('/expenses/{id}/attachment', [ExpenseController::class, 'attachment']);

/*
|--------------------------------------------------------------------------
| PUBLIC VISITOR APIS (Website, Blogs, Useful Links, Contact Us)
|--------------------------------------------------------------------------
*/
Route::prefix('visitor')->group(function () {
    Route::get('blogs', [VisitorController::class, 'getBlogs']);
    Route::get('blogs/{slug}', [VisitorController::class, 'getBlogBySlug']);
    Route::post('blogs/{id}/like', [VisitorController::class, 'likeBlog']);
    Route::get('crm-pages', [VisitorController::class, 'getCrmPages']);
    Route::get('crm-pages/{slug}', [VisitorController::class, 'getCrmPageBySlug']);
    Route::post('contact', [VisitorController::class, 'submitContact']);
});

/*
|--------------------------------------------------------------------------
| 2. PROTECTED CRM APIS (Requires Valid auth:sanctum Token)
|--------------------------------------------------------------------------
| All internal CRM operations, leads, users, deals, payments, quotes,
| billing, and reports are protected by Sanctum token authentication.
*/
Route::middleware('auth:sanctum')->group(function () {
    // Current Authenticated User & Profile
    Route::get('/user', function (Request $request) {
        return $request->user();
    });
    Route::get('/auth/profile', [AuthController::class, 'profile']);
    Route::put('/auth/profile', [AuthController::class, 'updateProfile']);
    Route::post('/auth/change-password', [AuthController::class, 'changePassword']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    // Dedicated Super Admin Live Dashboard API
    Route::get('dashboard/stats', [DashboardController::class, 'stats']);
    Route::get('dashboard/sales-executive-stats', [DashboardController::class, 'salesExecutiveStats']);
    Route::get('dashboard/receptionist-stats', [DashboardController::class, 'receptionistStats']);
    Route::get('dashboard/accountant-stats', [DashboardController::class, 'accountantStats']);

    // Accountant Dedicated APIs
    Route::prefix('accountant')->group(function () {
        Route::get('/dashboard/stats', [DashboardController::class, 'accountantStats']);
    });

    // Receptionist Dedicated APIs
    Route::prefix('receptionist')->group(function () {
        Route::get('/dashboard/stats', [DashboardController::class, 'receptionistStats']);
    });

    // Sales Executive Dedicated APIs (Strictly scoped to authenticated user)
    Route::prefix('sales-executive')->group(function () {
        Route::get('/dashboard/stats', [DashboardController::class, 'salesExecutiveStats']);
        Route::get('/leads', [SalesExecutiveLeadController::class, 'index']);
        Route::get('/leads/{lead}', [SalesExecutiveLeadController::class, 'show']);
        Route::get('/leads/{lead}/follow-ups', [FollowUpController::class, 'getByLead']);
        Route::post('/leads/{lead}/follow-ups', [FollowUpController::class, 'store']);
    });

    // Lead Sources Master CRUD API
    Route::apiResource('lead-sources', LeadSourceController::class);

    // Lead Statuses Master CRUD API
    Route::apiResource('lead-statuses', LeadStatusController::class);

    // Brand Master CRUD API
    Route::get('brands/stats', [BrandController::class, 'stats']);
    Route::post('brands/{id}', [BrandController::class, 'update']); // Multipart logo upload & PUT fallback
    Route::apiResource('brands', BrandController::class);

    // Vehicle Model Master CRUD API
    Route::get('models/stats', [VehicleModelController::class, 'stats']);
    Route::apiResource('models', VehicleModelController::class);

    // Vehicle Variant Master CRUD & Bulk Price Update API
    Route::post('variants/bulk-update-prices', [VehicleVariantController::class, 'bulkUpdatePrices']);
    Route::apiResource('variants', VehicleVariantController::class);

    // Customer Leads Bulk Operations API
    Route::post('leads/bulk-delete', [LeadController::class, 'bulkDelete']);
    Route::post('leads/bulk-status', [LeadController::class, 'bulkStatus']);
    Route::post('leads/bulk-priority', [LeadController::class, 'bulkPriority']);
    Route::post('leads/bulk-assign', [LeadController::class, 'bulkAssign']);
    Route::post('leads/bulk-import', [LeadController::class, 'bulkImport']);
    Route::post('leads/import', [LeadController::class, 'bulkImport']);
    Route::post('leads/log-export', [LeadController::class, 'logExport']);

    // Specific Lead Assignment History Route
    Route::get('leads/{id}/assignments', [LeadAssignmentHistoryController::class, 'getByLead']);

    // Unified Lead Follow-Ups API (Role Managed)
    Route::get('follow-ups/stats', [FollowUpController::class, 'stats']);
    Route::get('leads/{id}/follow-ups', [FollowUpController::class, 'getByLead']);
    Route::post('leads/{id}/follow-ups', [FollowUpController::class, 'store']);
    Route::post('follow-ups/{id}/restore', [FollowUpController::class, 'restore']);
    Route::delete('follow-ups/{id}/force', [FollowUpController::class, 'forceDelete']);
    Route::apiResource('follow-ups', FollowUpController::class);

    // Daily Call Recordings Upload & Audit APIs (Sales Executive, Receptionist, Sales Manager, Super Admin)
    Route::prefix('call-recordings')->group(function () {
        Route::get('/', [CallRecordingController::class, 'index']);
        Route::get('/summary', [CallRecordingController::class, 'dailySummary']);
        Route::get('/staff/{userId}', [CallRecordingController::class, 'staffDetail']);
        Route::post('/', [CallRecordingController::class, 'store']);
        Route::post('/delete-older-than-month', [CallRecordingController::class, 'deleteOlderThanMonth']);
        Route::get('/{id}/stream', [CallRecordingController::class, 'stream']);
        Route::post('/{id}/review', [CallRecordingController::class, 'review']);
        Route::delete('/{id}', [CallRecordingController::class, 'destroy']);
    });

    // Follow-up Discount Approval Workflow API (Admin & Sales Manager)
    Route::get('discount-approvals/pending', [DiscountApprovalController::class, 'pending']);
    Route::post('discount-approvals/{id}/action', [DiscountApprovalController::class, 'action']);
    Route::apiResource('discount-approvals', DiscountApprovalController::class);

    // Lead details & Quotations for Leads
    Route::get('leads/{id}/quotation', [QuotationController::class, 'getLeadForQuotation']);
    Route::get('leads/{id}/quotations', [QuotationController::class, 'getByLead']);

    // Lead Assignment History Master CRUD API
    Route::apiResource('lead-assignments', LeadAssignmentHistoryController::class);

    // Trigger Birthday & Anniversary Greetings Dispatch & Admin Toggles
    Route::get('leads/send-greetings-now', [LeadController::class, 'sendGreetingsNow']);
    Route::get('leads/wish-settings', [LeadController::class, 'getWishSettings']);
    Route::put('leads/wish-settings', [LeadController::class, 'updateWishSettings']);

    // Check Duplicate Phone on Lead Creation
    Route::get('leads/check-phone', [LeadController::class, 'checkPhone']);

    // Dedicated Live KPI Stats API for Lead Pipeline Cards
    Route::get('leads/stats', [LeadController::class, 'stats']);

    // Quick Inline Birth & Anniversary Dates Update API
    Route::match(['post', 'put', 'patch'], 'leads/{id}/dates', [LeadController::class, 'updateDates']);

    // Customer Leads Master CRUD API
    Route::post('leads/{id}/restore', [LeadController::class, 'restore']);
    Route::post('leads/bulk-restore', [LeadController::class, 'bulkRestore']);
    Route::delete('leads/{id}/force', [LeadController::class, 'forceDelete']);
    Route::apiResource('leads', LeadController::class);

    // Users Master CRUD & User Password API
    Route::get('users/stats', [UserController::class, 'stats']);
    Route::get('users/super-admins', [UserController::class, 'superAdmins']);
    Route::put('users/{id}/profile', [UserController::class, 'updateProfile']);
    Route::post('users/{id}/change-password', [UserController::class, 'changePassword']);
    Route::post('users/{id}/restore', [UserController::class, 'restore']);
    Route::delete('users/{id}/force', [UserController::class, 'forceDelete']);
    Route::apiResource('users', UserController::class);

    // Quotations API Routes
    Route::patch('quotations/{id}/status', [QuotationController::class, 'updateStatus']);
    Route::post('quotations/{id}/restore', [QuotationController::class, 'restore']);
    Route::delete('quotations/{id}/force', [QuotationController::class, 'forceDelete']);
    Route::post('quotations/{id}/send', [QuotationController::class, 'sendEmail']);
    Route::get('quotations/{id}/pdf', [QuotationController::class, 'downloadPdf']);
    Route::apiResource('quotations', QuotationController::class);

    // Deals & Bookings API Routes
    Route::get('deals/stats', [DealController::class, 'stats']);
    Route::get('deals/convert-lead/{leadId}', [DealController::class, 'getLeadForDeal']);
    Route::post('deals/convert-lead', [DealController::class, 'convertLead']);
    Route::post('deals/{id}/refund-cancel', [DealController::class, 'refundAndCancel']);
    Route::post('deals/{id}/price-revision/approve', [DealController::class, 'approvePriceRevision']);
    Route::post('deals/{id}/price-revision/reject', [DealController::class, 'rejectPriceRevision']);
    Route::post('deals/{id}/restore', [DealController::class, 'restore']);
    Route::delete('deals/{id}/force', [DealController::class, 'forceDelete']);
    Route::get('deals/{dealId}/payments', [DealPaymentController::class, 'getByDeal']);
    Route::apiResource('deals', DealController::class);

    // Deal Payments & Payment Receipts API Routes
    Route::get('payments/stats', [DealPaymentController::class, 'stats']);
    Route::get('payments/pending-clearance', [DealPaymentController::class, 'getPendingClearances']);
    Route::post('payments/{id}/verify', [DealPaymentController::class, 'verify']);
    Route::post('payments/{id}/invoice-approve', [DealPaymentController::class, 'approveInvoice']);
    Route::post('payments/{id}/invoice-reject', [DealPaymentController::class, 'rejectInvoice']);
    Route::apiResource('payments', DealPaymentController::class);

    // Expense Master & Expense Tracking API Routes
    Route::patch('expense-categories/{id}/toggle-status', [ExpenseCategoryController::class, 'toggleStatus']);
    Route::apiResource('expense-categories', ExpenseCategoryController::class);
    Route::get('expenses/stats', [ExpenseController::class, 'stats']);
    Route::apiResource('expenses', ExpenseController::class);

    // Field Sales Executive KM Travel Logs & Payment API Routes
    Route::get('km-logs/summary', [KmLogController::class, 'summary']);
    Route::get('km-logs/rate', [KmLogController::class, 'getRate']);
    Route::put('km-logs/rate', [KmLogController::class, 'updateRate']);
    Route::post('km-logs/pay', [KmLogController::class, 'processPayment']);
    Route::apiResource('km-logs', KmLogController::class);

    // Vehicle Insurance & Renewal Reminders API Routes
    Route::get('insurance-companies/stats', [InsuranceCompanyController::class, 'stats']);
    Route::get('insurance-companies/active-list', [InsuranceCompanyController::class, 'activeList']);
    Route::apiResource('insurance-companies', InsuranceCompanyController::class);

    Route::get('insurances', [InsuranceController::class, 'index']);
    Route::post('insurances/store', [InsuranceController::class, 'store']);
    Route::put('insurances/{id}', [InsuranceController::class, 'update']);
    Route::patch('insurances/{id}', [InsuranceController::class, 'update']);
    Route::post('insurances/{id}/renew', [InsuranceController::class, 'renew']);
    Route::delete('insurances/{id}', [InsuranceController::class, 'destroy']);
    Route::post('insurances/{id}/restore', [InsuranceController::class, 'restore']);
    Route::delete('insurances/{id}/force', [InsuranceController::class, 'forceDelete']);

    // Separate Dedicated API Routes for All Insurance Records Page
    Route::get('insurance-records', [InsuranceController::class, 'getInsuranceRecords']);
    Route::put('insurance-records/{id}', [InsuranceController::class, 'update']);
    Route::patch('insurance-records/{id}', [InsuranceController::class, 'update']);
    Route::post('insurance-records/{id}/renew', [InsuranceController::class, 'renew']);
    Route::delete('insurance-records/{id}', [InsuranceController::class, 'destroy']);
    Route::post('insurance-records/{id}/restore', [InsuranceController::class, 'restore']);
    Route::delete('insurance-records/{id}/force', [InsuranceController::class, 'forceDelete']);

    // Reports & Dealership Analytics API Routes
    Route::prefix('reports')->group(function () {
        Route::get('dealership-analytics', [ReportController::class, 'dealershipAnalytics']);
        Route::get('kpi-summary', [ReportController::class, 'kpiSummary']);
        Route::get('conversion-funnel', [ReportController::class, 'conversionFunnel']);
        Route::get('lead-source-attribution', [ReportController::class, 'leadSourceAttribution']);
        Route::get('executive-leaderboard', [ReportController::class, 'executiveLeaderboard']);
        Route::get('staff-performance', [ReportController::class, 'staffPerformance']);
        Route::get('staff-performance/{userId}', [ReportController::class, 'staffPerformanceDetail']);
        Route::get('overdue-followups', [ReportController::class, 'overdueFollowUps']);
        Route::get('export', [ReportController::class, 'exportReportData']);
    });

    // Vehicle Price Master & Calculator API Routes
    Route::prefix('price-master')->group(function () {
        Route::get('/', [VehiclePriceMasterController::class, 'getPricingMaster']);
        Route::get('variant/{id}', [VehiclePriceMasterController::class, 'getVariantPricing']);
        Route::post('update-price', [VehiclePriceMasterController::class, 'updateAndPublishPrice']);
        Route::post('calculate-on-road', [VehiclePriceMasterController::class, 'calculateOnRoad']);
        Route::get('revisions', [VehiclePriceMasterController::class, 'getPriceRevisions']);
        Route::post('send-quotation', [VehiclePriceMasterController::class, 'sendQuotation']);
        Route::get('export', [VehiclePriceMasterController::class, 'exportPriceMaster']);
    });

    // Generate Invoice & Token Billing API Routes
    Route::prefix('token-billing')->group(function () {
        Route::get('/', [TokenBillingController::class, 'getTokenBillingDashboard']);
        Route::get('kpis', [TokenBillingController::class, 'getKpis']);
        Route::get('tokens', [TokenBillingController::class, 'getCustomerTokens']);
        Route::post('tokens', [TokenBillingController::class, 'storeToken']);
        Route::get('tokens/{id}', [TokenBillingController::class, 'getSingleTokenLedger']);
        Route::get('invoices', [TokenBillingController::class, 'getAllInvoices']);
        Route::post('generate-invoice', [TokenBillingController::class, 'generateInvoice']);
        Route::get('export-csv', [TokenBillingController::class, 'exportInvoicesCsv']);
        Route::post('reset-demo', [TokenBillingController::class, 'resetDemo']);
    });

    // Activity Logs & Audit Trail APIs
    Route::prefix('activity-logs')->group(function () {
        Route::get('/', [ActivityLogController::class, 'index']);
        Route::get('/filters', [ActivityLogController::class, 'getFilters']);
        Route::get('/export', [ActivityLogController::class, 'export']);
        Route::post('/log-action', [ActivityLogController::class, 'logAction']);
        Route::delete('/clean-old', [ActivityLogController::class, 'cleanOldLogs']);
    });

    // CMS & Website Management APIs
    Route::apiResource('blogs', BlogController::class);
    Route::match(['post', 'put', 'patch'], 'blogs/{id}', [BlogController::class, 'updateWithFile']);
    Route::patch('blogs/{id}/status', [BlogController::class, 'toggleStatus']);

    Route::apiResource('crm-pages', CrmPageController::class);
    Route::match(['post', 'put', 'patch'], 'crm-pages/{id}', [CrmPageController::class, 'updateWithFile']);
    Route::patch('crm-pages/{id}/status', [CrmPageController::class, 'toggleStatus']);

    Route::get('contact-inquiries', [ContactInquiryController::class, 'index']);
    Route::get('contact-inquiries/{id}', [ContactInquiryController::class, 'show']);
    Route::delete('contact-inquiries/{id}', [ContactInquiryController::class, 'destroy']);

    // Mobile App Force Update Version Management (Super Admin only)
    Route::prefix('admin/app-version')->group(function () {
        Route::get('/', [AppVersionController::class, 'index']);
        Route::get('/maintenance', [AppVersionController::class, 'getMaintenance']);
        Route::post('/maintenance', [AppVersionController::class, 'updateMaintenance']);
        Route::post('/', [AppVersionController::class, 'store']);
        Route::put('/', [AppVersionController::class, 'update']);
        Route::put('/{id}', [AppVersionController::class, 'update']);
        Route::delete('/{id}', [AppVersionController::class, 'destroy']);
    });

    // App Push & In-App Notifications
    Route::prefix('notifications')->group(function () {
        Route::get('/', [NotificationController::class, 'index']);
        Route::post('/device-token', [NotificationController::class, 'registerDeviceToken']);
        Route::delete('/device-token', [NotificationController::class, 'removeDeviceToken']);
        Route::post('/{id}/read', [NotificationController::class, 'markAsRead']);
        Route::post('/read-all', [NotificationController::class, 'markAllAsRead']);
    });
});
