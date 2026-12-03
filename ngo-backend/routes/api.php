<?php

use App\Http\Controllers\Api\V1\ArrearsController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\BranchController;
use App\Http\Controllers\Api\V1\ClerkWebhookController;
use App\Http\Controllers\Api\V1\CollateralController;
use App\Http\Controllers\Api\V1\CollectionController;
use App\Http\Controllers\Api\V1\ContractController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\CustomerRegistrationController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DisbursementController;
use App\Http\Controllers\Api\V1\DueController;
use App\Http\Controllers\Api\V1\FinancingApplicationController;
use App\Http\Controllers\Api\V1\GlController;
use App\Http\Controllers\Api\V1\GuaranteeController;
use App\Http\Controllers\Api\V1\GuarantorController;
use App\Http\Controllers\Api\V1\LoanController;
use App\Http\Controllers\Api\V1\OrganizationController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\ReversalRequestController;
use App\Http\Controllers\Api\V1\SavingsController;
use App\Http\Controllers\Api\V1\ScheduleController;
use App\Http\Controllers\Api\V1\SettingsController;
use App\Http\Controllers\Api\V1\StaffController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // 1. Public Authentication & Info
    Route::post('/auth/login', [AuthController::class, 'login'])->name('login');
    Route::get('/health', fn () => response()->json(['status' => 'ok', 'timestamp' => now()]));
    Route::post('/webhooks/clerk', ClerkWebhookController::class);

    Route::middleware('auth:clerk')->group(function () {
        Route::post('/organizations/synchronize', [OrganizationController::class, 'synchronize']);
    });

    Route::middleware('auth:sanctum')->post('/auth/logout', [AuthController::class, 'logout']);

    Route::middleware(['auth:clerk,sanctum', 'organization'])->group(function () {
        Route::get('/organizations/current', [OrganizationController::class, 'show']);
        Route::put('/organizations/current', [OrganizationController::class, 'update']);
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::get('/settings', [SettingsController::class, 'show']);
        Route::put('/organizations/current/guarantee-policy', [OrganizationController::class, 'updateGuaranteePolicy'])
            ->middleware('role:admin');
        Route::put('/organizations/current/collateral-policy', [OrganizationController::class, 'updateCollateralPolicy'])
            ->middleware('role:admin');
        Route::put('/organizations/current/financing-policy', [OrganizationController::class, 'updateFinancingPolicy'])
            ->middleware('role:admin');
    });

    // Keep Sanctum only while existing accounts are imported into Clerk; this group is pinned to the legacy tenant.
    Route::middleware(['auth:clerk,sanctum', 'organization'])->group(function () {
        Route::middleware('role:admin,manager,staff,customer')->group(function () {
            Route::get('/customers', [CustomerController::class, 'index']);
            Route::get('/customers/{id}', [CustomerController::class, 'show']);
            Route::get('/loans', [LoanController::class, 'index']);
            Route::get('/loans/{id}', [LoanController::class, 'show']);
            Route::get('/loans/{id}/schedule', [LoanController::class, 'schedule']);
            Route::get('/collections', [CollectionController::class, 'index']);
            Route::get('/collections/{id}', [CollectionController::class, 'show']);
            Route::get('/collections/{id}/receipt', [CollectionController::class, 'receipt']);
            Route::get('/savings', [SavingsController::class, 'index']);
            Route::get('/savings/{id}', [SavingsController::class, 'show']);
        });

        // Staff-level and above
        Route::middleware('role:admin,manager,staff')->group(function () {
            // Guarantor registration, verification queue and commitment proposals.
            Route::get('/guarantors', [GuarantorController::class, 'index']);
            Route::get('/guarantors/summary', [GuarantorController::class, 'summary']);
            Route::post('/guarantors', [GuarantorController::class, 'store']);
            Route::get('/guarantors/{guarantor}', [GuarantorController::class, 'show']);
            Route::put('/guarantors/{guarantor}', [GuarantorController::class, 'update']);
            Route::post('/guarantors/{guarantor}/submit', [GuarantorController::class, 'submit']);
            Route::post('/guarantors/{guarantor}/documents', [GuarantorController::class, 'uploadDocument']);
            Route::get('/guarantors/{guarantor}/documents/{document}', [GuarantorController::class, 'downloadDocument']);
            Route::post('/guarantors/{guarantor}/assessments', [GuarantorController::class, 'storeAssessment']);
            Route::post('/guarantors/{guarantor}/deactivate', [GuarantorController::class, 'deactivate']);
            Route::get('/guarantees', [GuaranteeController::class, 'index']);
            Route::post('/guarantees', [GuaranteeController::class, 'store']);

            // Collateral register, valuation, verification, pledges and release.
            Route::get('/collaterals', [CollateralController::class, 'index']);
            Route::get('/collaterals/summary', [CollateralController::class, 'summary']);
            Route::post('/collaterals', [CollateralController::class, 'store']);
            Route::get('/collaterals/{collateral}', [CollateralController::class, 'show']);
            Route::put('/collaterals/{collateral}', [CollateralController::class, 'update']);
            Route::post('/collaterals/{collateral}/submit', [CollateralController::class, 'submit']);
            Route::post('/collaterals/{collateral}/documents', [CollateralController::class, 'uploadDocument']);
            Route::get('/collaterals/{collateral}/documents/{document}', [CollateralController::class, 'downloadDocument']);
            Route::post('/collaterals/{collateral}/valuations', [CollateralController::class, 'storeValuation']);
            Route::post('/collaterals/{collateral}/pledges', [CollateralController::class, 'pledge']);

            // Financing applications: register, documents, guarantor/collateral links.
            Route::get('/financing-applications', [FinancingApplicationController::class, 'index']);
            Route::get('/financing-applications/summary', [FinancingApplicationController::class, 'summary']);
            Route::post('/financing-applications', [FinancingApplicationController::class, 'store']);
            Route::get('/financing-applications/{financingApplication}', [FinancingApplicationController::class, 'show']);
            Route::put('/financing-applications/{financingApplication}', [FinancingApplicationController::class, 'update']);
            Route::post('/financing-applications/{financingApplication}/submit', [FinancingApplicationController::class, 'submit']);
            Route::post('/financing-applications/{financingApplication}/documents', [FinancingApplicationController::class, 'uploadDocument']);
            Route::get('/financing-applications/{financingApplication}/documents/{document}', [FinancingApplicationController::class, 'downloadDocument']);
            Route::post('/financing-applications/{financingApplication}/guarantors', [FinancingApplicationController::class, 'attachGuarantor']);
            Route::delete('/financing-applications/{financingApplication}/guarantors/{link}', [FinancingApplicationController::class, 'detachGuarantor']);
            Route::post('/financing-applications/{financingApplication}/collaterals', [FinancingApplicationController::class, 'attachCollateral']);
            Route::delete('/financing-applications/{financingApplication}/collaterals/{link}', [FinancingApplicationController::class, 'detachCollateral']);

            // Dashboard & Metrics (branch-wide data)
            Route::get('/dashboard/summary', [DashboardController::class, 'summary']);
            Route::get('/dashboard/trends', [DashboardController::class, 'trends']);

            // Customers
            Route::post('/customers', [CustomerController::class, 'store']);
            Route::put('/customers/{id}', [CustomerController::class, 'update']);
            Route::get('/customer-registrations', [CustomerRegistrationController::class, 'index']);
            Route::post('/customer-registrations', [CustomerRegistrationController::class, 'store']);
            Route::get('/customer-registrations/{customerRegistration}', [CustomerRegistrationController::class, 'show']);
            Route::put('/customer-registrations/{customerRegistration}', [CustomerRegistrationController::class, 'update']);
            Route::post('/customer-registrations/{customerRegistration}/submit', [CustomerRegistrationController::class, 'submit']);
            Route::post('/customer-registrations/{customerRegistration}/documents', [CustomerRegistrationController::class, 'uploadDocument']);
            Route::get('/customer-registrations/{customerRegistration}/documents/{key}', [CustomerRegistrationController::class, 'downloadDocument']);

            // Loans
            Route::post('/loans', [LoanController::class, 'store']);

            // Due Installments Recovery Queue
            Route::get('/installments/due', [DueController::class, 'index']);

            // Operations: disbursements, contracts, schedules, arrears
            Route::get('/disbursements', [DisbursementController::class, 'index']);
            Route::get('/disbursements/summary', [DisbursementController::class, 'summary']);
            Route::post('/disbursements', [DisbursementController::class, 'store']);
            Route::get('/disbursements/{id}', [DisbursementController::class, 'show']);
            Route::post('/disbursements/{id}/authorize', [DisbursementController::class, 'authorize']);
            Route::post('/disbursements/{id}/execute', [DisbursementController::class, 'execute']);
            Route::post('/disbursements/{id}/fail', [DisbursementController::class, 'fail']);
            Route::post('/disbursements/{id}/cancel', [DisbursementController::class, 'cancel']);
            Route::get('/contracts', [ContractController::class, 'index']);
            Route::get('/contracts/{id}', [ContractController::class, 'show']);
            Route::patch('/contracts/{id}/murabaha/procurement', [ContractController::class, 'updateMurabahaProcurement']);
            Route::post('/contracts/{id}/murabaha/evidence', [ContractController::class, 'uploadMurabahaEvidence']);
            Route::post('/contracts/{id}/murabaha/verify-ownership', [ContractController::class, 'verifyMurabahaOwnership']);
            Route::post('/contracts/{id}/murabaha/execute-sale', [ContractController::class, 'executeMurabahaSale']);
            Route::get('/schedules', [ScheduleController::class, 'index']);
            Route::get('/schedules/summary', [ScheduleController::class, 'summary']);
            Route::get('/arrears', [ArrearsController::class, 'index']);
            Route::get('/arrears/summary', [ArrearsController::class, 'summary']);
            Route::get('/loans/{loanId}/recovery-activities', [ArrearsController::class, 'activities']);
            Route::post('/loans/{loanId}/recovery-activities', [ArrearsController::class, 'storeActivity']);

            // Collections
            Route::post('/collections', [CollectionController::class, 'store']);
            Route::post('/collections/{id}/reverse', [CollectionController::class, 'reverse']);

            // Savings transactions
            Route::post('/savings/{id}/deposit', [SavingsController::class, 'deposit']);
            Route::post('/savings/{id}/withdraw', [SavingsController::class, 'withdraw']);

            // General Ledger (reads + reversal requests; writes are admin-only below)
            Route::get('/gl/accounts', [GlController::class, 'accounts']);
            Route::get('/gl/journals', [GlController::class, 'journals']);
            Route::get('/gl/journals/{id}', [GlController::class, 'journal']);
            Route::get('/gl/periods', [GlController::class, 'periods']);
            Route::get('/gl/periods/{id}/close-readiness', [GlController::class, 'closeReadiness']);
            Route::post('/gl/journals/{id}/reverse', [GlController::class, 'reverseJournal']);

            // Reversal maker-checker queue
            Route::get('/reversal-requests', [ReversalRequestController::class, 'index']);

            // Branches & Staff (reads)
            Route::get('/branches', [BranchController::class, 'index']);
            Route::get('/branches/{id}', [BranchController::class, 'show']);
            Route::get('/staff', [StaffController::class, 'index']);
            Route::get('/staff/{id}', [StaffController::class, 'show']);

            // Reports
            Route::get('/reports/daily-collection', [ReportController::class, 'dailyCollection']);
            Route::get('/reports/loan-portfolio', [ReportController::class, 'loanPortfolio']);
            Route::get('/reports/savings', [ReportController::class, 'savingsLedger']);
            Route::get('/reports/branch-audit', [ReportController::class, 'branchAudit']);
            Route::get('/reports/trial-balance', [ReportController::class, 'trialBalance']);
            Route::get('/reports/balance-sheet', [ReportController::class, 'balanceSheet']);
            Route::get('/reports/income-statement', [ReportController::class, 'incomeStatement']);

            // Staff management + reversal review: admin + branch managers
            Route::middleware('role:admin,manager')->group(function () {
                Route::post('/guarantors/{guarantor}/review', [GuarantorController::class, 'review']);
                Route::post('/guarantors/{guarantor}/assessments/{assessment}/review', [GuarantorController::class, 'reviewAssessment']);
                Route::post('/collaterals/{collateral}/review', [CollateralController::class, 'review']);
                Route::post('/collaterals/{collateral}/valuations/{valuation}/review', [CollateralController::class, 'reviewValuation']);
                Route::post('/collaterals/{collateral}/pledges/{pledge}/release', [CollateralController::class, 'release']);
                Route::post('/financing-applications/{financingApplication}/decision', [FinancingApplicationController::class, 'decision']);
                Route::put('/financing-applications/{financingApplication}/guarantors/{link}/review', [FinancingApplicationController::class, 'reviewGuarantorLink']);
                Route::put('/financing-applications/{financingApplication}/collaterals/{link}/review', [FinancingApplicationController::class, 'reviewCollateralLink']);
                Route::post('/guarantees/{guarantee}/approve', [GuaranteeController::class, 'approve']);
                Route::post('/guarantees/{guarantee}/activate', [GuaranteeController::class, 'activate']);
                Route::post('/guarantees/{guarantee}/release', [GuaranteeController::class, 'release']);
                Route::post('/guarantees/{guarantee}/dispute', [GuaranteeController::class, 'dispute']);
                Route::post('/customer-registrations/{customerRegistration}/review', [CustomerRegistrationController::class, 'review']);
                Route::post('/customer-registrations/{customerRegistration}/guarantors/{guarantor}/review', [CustomerRegistrationController::class, 'reviewGuarantor']);
                Route::post('/staff', [StaffController::class, 'store']);
                Route::put('/staff/{id}', [StaffController::class, 'update']);
                Route::post('/reversal-requests/{id}/approve', [ReversalRequestController::class, 'approve']);
                Route::post('/reversal-requests/{id}/reject', [ReversalRequestController::class, 'reject']);

                // Manual journal lifecycle: maker drafts + submits; a different
                // designated checker approves or rejects (enforced in PostingService).
                Route::post('/gl/journals', [GlController::class, 'storeJournal']);
                Route::put('/gl/journals/{id}', [GlController::class, 'updateJournal']);
                Route::post('/gl/journals/{id}/submit', [GlController::class, 'submitJournal']);
                Route::post('/gl/journals/{id}/approve', [GlController::class, 'approveJournal']);
                Route::post('/gl/journals/{id}/reject', [GlController::class, 'rejectJournal']);
                Route::post('/gl/periods/{id}/close', [GlController::class, 'closePeriod']);
                Route::post('/gl/periods/{id}/reopen', [GlController::class, 'reopenPeriod']);
                Route::post('/gl/periods/{id}/lock', [GlController::class, 'lockPeriod']);
            });

            // Branches, org settings & GL writes: admin only
            Route::middleware('role:admin')->group(function () {
                Route::put('/settings', [SettingsController::class, 'update']);
                Route::post('/branches', [BranchController::class, 'store']);
                Route::put('/branches/{id}', [BranchController::class, 'update']);
                Route::post('/gl/accounts', [GlController::class, 'storeAccount']);
            });
        });
    });
});
