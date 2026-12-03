<?php

use App\Http\Controllers\DailyLogController;
use App\Http\Controllers\RecordActivityController;

use App\Http\Controllers\DeleteAllRowsFromCaching;
use App\Http\Controllers\DeleteMultiRowsFromCaching;
use App\Http\Controllers\getUploadPercentage;
use App\Http\Controllers\Helpers\DeleteSingleRecordController;
use App\Http\Controllers\RemoveCompanyController;
use App\Http\Controllers\RemoveUsercontroller;
use App\Http\Controllers\SalesGatheringTestController;
use App\Models\Company;
use App\Models\Test;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Mcamara\LaravelLocalization\Facades\LaravelLocalization;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

Route::group(
    [
        'prefix' => LaravelLocalization::setLocale(),
        'middleware' => ['localeSessionRedirect', 'localizationRedirect', 'localeViewPath'],
    ],
    function () {
        // Security (SEC-19): no public sign-up. Accounts are created by an administrator from the Users screen.
        Auth::routes(['register' => false]);

        // Security (SEC-17): the two public e-mail/password forms get a rate limit (login has its own
        // lock-out). Declared AFTER Auth::routes() so these replace the unthrottled versions.
        Route::post('password/email', 'Auth\\ForgotPasswordController@sendResetLinkEmail')->middleware('throttle:6,1')->name('password.email');
        Route::post('password/reset', 'Auth\\ResetPasswordController@reset')->middleware('throttle:6,1')->name('password.update');

        Route::middleware(['auth', 'checkIfAccountExpired'])->group(function () {
    
            Route::post('remove-user', [RemoveUsercontroller::class, '__invoke'])->name('remove.user');
            Route::post('remove-company', [RemoveCompanyController::class, '__invoke'])->name('remove.company');

            Route::resource('companySection', 'CompanyController')->except(['show']);
            Route::get('user/create/{company?}', 'UserController@create')->middleware('isCashManagement')->name('user.create');
            Route::get('user/all/{company?}', 'UserController@index')->middleware('isCashManagement')->name('user.index');
            Route::post('user/{company?}', 'UserController@store')->middleware('isCashManagement')->name('user.store');
            Route::get('user/{user}/edit/{company?}', 'UserController@edit')->middleware('isCashManagement')->name('user.edit');
            Route::put('user/{user}/{company?}', 'UserController@update')->middleware('isCashManagement')->name('user.update');
            Route::delete('user/{user}/{company?}', 'UserController@destroy')->middleware('isCashManagement')->name('user.destroy');

            Route::get('profile', 'ProfileController@edit')->name('profile.edit');
            Route::put('profile', 'ProfileController@update')->name('profile.update');
            Route::post('toggle-theme', 'ProfileController@toggleTheme')->name('theme.toggle');

            /**
             * Messaging: user-to-user chat + "Super Message" support
             * tickets. Deliberately NOT under the {company} prefix — a
             * user's inbox and their ability to reach Super Admin support
             * shouldn't depend on which company they currently have open.
             * See app/Http/Controllers/MessagingController.php.
             */
            Route::group(['prefix' => 'messages', 'as' => 'messages.'], function () {
                Route::get('/', 'MessagingController@index')->name('index');
                /**
                 * ⚠️ Must stay ABOVE GET /{conversation}: routes match in
                 * declaration order, so a literal /messages/poll declared
                 * after it would be swallowed by the {conversation} binding
                 * and 404 as "no such conversation".
                 */
                Route::get('/poll', 'MessagingController@poll')->name('poll');
                Route::get('/{conversation}', 'MessagingController@show')->name('show');
                Route::get('/{conversation}/updates', 'MessagingController@updates')->name('updates');
                Route::post('/start', 'MessagingController@startDirect')->name('start');
                Route::post('/support', 'MessagingController@startSupport')->name('support.start');
                Route::post('/{conversation}/send', 'MessagingController@send')->name('send');
                Route::delete('/{conversation}/messages/{message}', 'MessagingController@deleteMessage')->name('delete');
                Route::post('/{conversation}/read', 'MessagingController@markRead')->name('read');
                Route::patch('/{conversation}/status', 'MessagingController@updateStatus')->name('status');
            });

            /**
             * ⚠️ Verb before {user}, never `user-permissions/{user}/…`.
             *
             * canViewCurrentCompany reads Request()->segment(2) and treats
             * it as a company id whenever it is numeric. The old shape put
             * the USER id in that position, so the screen only worked
             * because every URL normally carries a /{locale} prefix —
             * remove or change that and it 403s on a "company" that was
             * never a company. Same fix as the roles routes above.
             */
            Route::group(['prefix' => 'user-permissions', 'as' => 'user.permissions.'], function () {
                Route::get('/edit/{user}/{company?}', 'UsersAndPermissionsController@edit')->middleware('isCashManagement')->name('edit');
                Route::post('/update/{user}', 'UsersAndPermissionsController@update')->name('update');
            });

            /**
             * Role Management — create roles and decide what each one
             * can do. Guarded centrally by EnforcePermission through
             * RoutePermissionMap (role.view / role.create / role.update
             * / role.delete); the explicit `permission:` middleware here
             * is belt-and-braces so the requirement is visible at the
             * route definition and survives any future map edit.
             */
            /**
             * ⚠️ The second URL segment is deliberately a literal verb,
             * never a bare {role} id.
             *
             * canViewCurrentCompany reads `Request()->segment(2)` and
             * treats it as a company id whenever it is numeric — which
             * only works because every URL normally carries a /{locale}
             * prefix (hideDefaultLocaleInURL is false). A route shaped
             * `roles/{role}/...` puts a number in that position the
             * moment the prefix is absent, and the middleware then 403s
             * on a company id that was never a company id.
             *
             * `roles/edit/{role}` keeps segment 2 non-numeric in every
             * configuration. This mirrors the shape the app already uses
             * elsewhere, e.g. `financial-institutions/edit/{financialInstitution}`.
             */
            Route::group(['prefix' => 'roles', 'as' => 'roles.'], function () {
                Route::get('/all/{company?}', 'RoleController@index')->middleware('permission:role.view')->name('index');
                Route::get('/create/{company?}', 'RoleController@create')->middleware('permission:role.create')->name('create');
                Route::post('/store/{company?}', 'RoleController@store')->middleware('permission:role.create')->name('store');
                Route::get('/edit/{role}/{company?}', 'RoleController@edit')->middleware('permission:role.update')->name('edit');
                Route::put('/update/{role}/{company?}', 'RoleController@update')->middleware('permission:role.update')->name('update');
                Route::delete('/destroy/{role}/{company?}', 'RoleController@destroy')->middleware('permission:role.delete')->name('destroy');
            });
            Route::get('/', 'HomeController@index')->name('home');

            Route::prefix('{company}')->group(function () {
                Route::get('update-currency-account-based-on-currency/{financialInstitution}', 'UpdateCurrentAccountBasedOnCurrencyController@index')->name('update.current.account.based.on.currency');

                /**
                 * Per-record history, read by the timeline modal.
                 * Authorization is derived from the subject's own module
                 * inside the controller (you may read the log of what you
                 * may view), which is why this sits in PUBLIC_ROUTES —
                 * the map cannot express "depends on the {subject}".
                 */
                Route::get('record-activity/{subject}/{id}', RecordActivityController::class)->name('record.activity');
                /**
                 * * السجل اليومي : كل التعديلات المسجّلة في مكان واحد ،
                 * * مقسّمة على تابات حسب نوع السجل
                 */
                Route::get('daily-logs', DailyLogController::class)->name('daily-logs.index');

                /**
                 * * مراجعة الحركات المالية — راوت واحد لكل الأنواع ، و النوع
                 * * بيتشاف في قايمة مقفولة جوه الكونترولر
                 */
                Route::patch('movement-review/{movement}/{id}', 'MovementReviewController@update')->name('movement.review.update');

                Route::get('checkIfJobFinished/{modelName}', 'SalesGatheringTestController@activeJob')->name('active.job');

                Route::get('/redirect', 'HomeController@redirectFun')->name('home.redirect');

                Route::get('salesGatheringImport/{model}/cached-row/{rowId}/edit', 'SalesGatheringTestController@editCachedRow')->name('salesGatheringTest.editCachedRow');
                Route::put('salesGatheringImport/{model}/cached-row/{rowId}', 'SalesGatheringTestController@updateCachedRow')->name('salesGatheringTest.updateCachedRow');
                Route::any('salesGatheringImport/{model}', 'SalesGatheringTestController@import')->name('salesGatheringImport');
                Route::post('SalesGathering/insertToMainTable/{modelName}', 'SalesGatheringTestController@insertToMainTable')->name('salesGatheringTest.insertToMainTable');
                /**
                 * * بيرجّع شاشة الرفع لحالتها الأولى لما الـ job يقف أو يفشل
                 * * عشان المستخدم يقدر يرفع الملف تاني
                 */
                Route::post('SalesGathering/reset-import/{model}', 'SalesGatheringTestController@resetImport')->name('salesGatheringTest.resetImport');

                Route::get('salesGathering/export/{model}', 'SalesGatheringController@export')->name('salesGathering.export');


                Route::resource('salesGathering', 'SalesGatheringController')->except(['create', 'update']);

                // ⚠️ لازم تفضل فوق الراوت اللي تحتها : {loanId?} بيبلع أي
                // سيجمنت ، فـ /print كان هيتقرا كـ loanId
                Route::get('uploading/{model}/print', 'SalesGatheringController@print')->name('print.uploading');
                Route::get('uploading/{model}/{loanId?}', 'SalesGatheringController@index')->name('view.uploading');
                Route::delete('uploading/{modelName}/delete-all', 'SalesGatheringController@destroyAll')->name('uploading.destroy.all');

                /**
                 * ⚠️ Was `Route::get(...)` — a GET request that
                 * mass-deleted a table, triggerable from any external
                 * page with no CSRF token (2026-08 audit, F-02).
                 * DELETE puts it behind VerifyCsrfToken; the controller
                 * whitelists {model} and demands a bulk-delete right.
                 */
                Route::delete('Truncate/{model}', 'DeletingClass@truncate')->name('truncate');
                Route::delete('DeleteMultipleRows/{model}', 'DeletingClass@multipleRowsDeleting')->name('multipleRowsDelete');
                Route::delete('delete-model', [DeleteSingleRecordController::class, '__invoke'])->name('delete.model');

                // bank certificate of deposit
                Route::middleware('isCashManagement')->group(function () {

                    /**
                 * * Start Of Financial Institution Routes
                 */

                    Route::get('financial-institutions', 'FinancialInstitutionController@index')->name('view.financial.institutions');
                    Route::get('financial-institutions/create/{model?}', 'FinancialInstitutionController@create')->name('create.financial.institutions');
                    Route::post('financial-institutions/create', 'FinancialInstitutionController@store')->name('store.financial.institutions');
                    Route::get('financial-institutions/edit/{financialInstitution}', 'FinancialInstitutionController@edit')->name('edit.financial.institutions');
                    Route::put('financial-institutions/update/{financialInstitution}', 'FinancialInstitutionController@update')->name('update.financial.institutions');
                    Route::delete('financial-institutions/delete/{financialInstitution}', 'FinancialInstitutionController@destroy')->name('delete.financial.institutions');

                    // Route::get('get-financial-institution-accounts-number-based-on-currency/{financialInstitution}/{currency}', 'FinancialInstitutionController@getAccountNumbersBasedOnCurrency');

                    Route::post('leasing-companies/create', 'LeasingCompanyController@store')->name('leasing.companies.store');
                    Route::put('leasing-companies/update/{leasingCompany}', 'LeasingCompanyController@update')->name('leasing.companies.update');
                    Route::delete('leasing-companies/delete/{leasingCompany}', 'LeasingCompanyController@destroy')->name('leasing.companies.destroy');

                    Route::get('leasing-companies/{leasingCompany}/contracts', 'LeasingContractController@index')->name('leasing.contracts.index');
                    Route::get('leasing-companies/{leasingCompany}/contracts/create', 'LeasingContractController@create')->name('leasing.contracts.create');
                    Route::post('leasing-companies/{leasingCompany}/contracts/store', 'LeasingContractController@store')->name('leasing.contracts.store');
                    Route::get('leasing-companies/{leasingCompany}/contracts/{leasingContract}/statement', 'LeasingContractController@statement')->name('leasing.contracts.statement');
                    Route::get('leasing-companies/{leasingCompany}/contracts/{leasingContract}/edit', 'LeasingContractController@edit')->name('leasing.contracts.edit');
                    Route::put('leasing-companies/{leasingCompany}/contracts/{leasingContract}/update', 'LeasingContractController@update')->name('leasing.contracts.update');
                    Route::delete('leasing-companies/{leasingCompany}/contracts/{leasingContract}/delete', 'LeasingContractController@destroy')->name('leasing.contracts.destroy');
                    Route::delete('leasing-companies/{leasingCompany}/contracts/{leasingContract}/schedule', 'LeasingContractController@destroySchedule')->name('leasing.contracts.schedule.destroy');

                    Route::post('factoring-companies/create', 'FactoringCompanyController@store')->name('factoring.companies.store');
                    Route::put('factoring-companies/update/{factoringCompany}', 'FactoringCompanyController@update')->name('factoring.companies.update');
                    Route::delete('factoring-companies/delete/{factoringCompany}', 'FactoringCompanyController@destroy')->name('factoring.companies.destroy');

                    Route::get('factoring-companies/{factoringCompany}/contracts', 'FactoringContractController@index')->name('factoring.contracts.index');
                    Route::get('factoring-companies/{factoringCompany}/contracts/create', 'FactoringContractController@create')->name('factoring.contracts.create');
                    Route::post('factoring-companies/{factoringCompany}/contracts/store', 'FactoringContractController@store')->name('factoring.contracts.store');
                    Route::get('factoring-companies/{factoringCompany}/contracts/{factoringContract}/edit', 'FactoringContractController@edit')->name('factoring.contracts.edit');
                    Route::put('factoring-companies/{factoringCompany}/contracts/{factoringContract}/update', 'FactoringContractController@update')->name('factoring.contracts.update');
                    Route::delete('factoring-companies/{factoringCompany}/contracts/{factoringContract}/delete', 'FactoringContractController@destroy')->name('factoring.contracts.destroy');
                    Route::post('factoring-companies/{factoringCompany}/contracts/{factoringContract}/renew', 'FactoringContractController@renew')->name('factoring.contracts.renew');
                    Route::delete('factoring-companies/{factoringCompany}/contracts/{factoringContract}/renew', 'FactoringContractController@deleteRenewal')->name('factoring.contracts.delete-renewal');

                    Route::get('financial-institutions/{financialInstitution}/add-account', 'FinancialInstitutionController@addAccount')->name('financial.institution.add.account');
                    Route::post('financial-institutions/{financialInstitution}/add-account', 'FinancialInstitutionController@storeAccount')->name('financial.institution.store.account');
                    Route::get('financial-institution-accounts/edit/{financialInstitutionAccount}', 'FinancialInstitutionAccountController@edit')->name('edit.financial.institutions.account');
                    Route::put('financial-institution-accounts/update/{financialInstitution}/{financialInstitutionAccount}', 'FinancialInstitutionAccountController@update')->name('update.financial.institutions.account');
                    Route::delete('financial-institution-accounts/delete/{financialInstitutionAccount}', 'FinancialInstitutionAccountController@destroy')->name('delete.financial.institutions.account');
                    Route::put('financial-institution-accounts/lock-or-unlock/{financialInstitutionAccount}', 'FinancialInstitutionAccountController@lockOrUnlock')->name('lock.or.unlock.financial.institutions.account');
                    Route::put('bank-accounts/lock-or-unlock/{accountType}/{accountId}', 'LockBankAccountController@lockOrUnlock')->name('lock.or.unlock.bank.account');

                    /**
                     * * Bank Accounts
                     * * لعرض الاكونتات الخاصة بالعميل في بنك معين او مؤسسة مالية
                     */
                    Route::get('financial-institutions/{financialInstitution}/bank-accounts', 'FinancialInstitutionController@viewAllAccounts')->name('view.all.bank.accounts');

                    /**
                     * * NEW (2026-07-25, project-owner requested): 5
                     * * read-only roll-up pages, one per facility type,
                     * * flattening data across ALL banks/companies —
                     * * see FinancialInstitutionFacilitiesController's
                     * * docblock for full rationale.
                     */
                    Route::get('financial-institution-facilities/bank-accounts', 'FinancialInstitutionFacilitiesController@bankAccounts')->name('financial-institution-facilities.bank-accounts');
                    Route::get('financial-institution-facilities/oda-mtl', 'FinancialInstitutionFacilitiesController@odaAndMtlFacilities')->name('financial-institution-facilities.oda-mtl');
                    Route::get('financial-institution-facilities/lg-lc', 'FinancialInstitutionFacilitiesController@lgLcFacilities')->name('financial-institution-facilities.lg-lc');
                    Route::get('financial-institution-facilities/leasing', 'FinancialInstitutionFacilitiesController@leasingFacilities')->name('financial-institution-facilities.leasing');
                    Route::get('financial-institution-facilities/factoring', 'FinancialInstitutionFacilitiesController@factoringFacilities')->name('financial-institution-facilities.factoring');

                    Route::post('add-new-partner', 'AddNewCustomerController@addNew')->name('add.new.partner')->middleware('noLocalPartnersForOdoo');
                    Route::post('add-new-partner/{type}', 'AddNewCustomerController@addNew2')->name('add.new.partner.type')->middleware('noLocalPartnersForOdoo');
                    Route::get('opening-balance/manage', 'OpeningBalancesController@manage')->name('opening-balance.manage');
                    Route::resource('opening-balance', 'OpeningBalancesController')->only(['index', 'store', 'update']);
                    Route::get('customers-opening-balance/manage', 'CustomerOpeningBalancesController@manage')->name('customers-opening-balance.manage');
                    Route::resource('customers-opening-balance', 'CustomerOpeningBalancesController')->only(['index', 'store', 'update']);
                    Route::get('suppliers-opening-balance/manage', 'SupplierOpeningBalancesController@manage')->name('suppliers-opening-balance.manage');
                    Route::resource('suppliers-opening-balance', 'SupplierOpeningBalancesController')->only(['index', 'store', 'update']);

                    /**
                     * Other Dues — non-invoice amounts owed either way with
                     * a partner, entered beside the Suppliers Opening
                     * Balance and dated on the company's opening date.
                     * `partners` feeds the searchable per-row select.
                     */
                    Route::get('other-dues', 'OtherDuesController@index')->name('other-dues.index');
                    Route::get('other-dues/partners', 'OtherDuesController@partners')->name('other-dues.partners');
                    Route::post('other-dues', 'OtherDuesController@store')->name('other-dues.store');
					Route::get('ajax-refresh-limits-chart', 'CustomerInvoiceDashboardController@refreshBankMovementChart')->name('refresh.chart.limits.data') ; // ajax request
					Route::get('/get-customers-from-currencies/{modelType}', 'AgingController@getCustomersFromBusinessUnitsAndCurrencies')->whereIn('modelType', ['CustomerInvoice', 'SupplierInvoice'])->name('get.customers.or.suppliers.from.business.units.currencies');
                    Route::get('/get-customers-for-settlement-of-opening-balance', 'MoneyReceivedController@getCustomersWithOpeningBalance')->name('get.customers.of.opening-balance');
                    Route::get('/get-suppliers-for-settlement-of-opening-balance', 'MoneyPaymentController@getSuppliersWithOpeningBalance')->name('get.suppliers.of.opening-balance');
					
                 
                    Route::group(['prefix'=>'general-settings'], function () {
                        Route::get('partners', 'PartnersController@index')->name('partners.index');
                        Route::get('partners/create', 'PartnersController@create')->name('partners.create')->middleware('noLocalPartnersForOdoo');
                        Route::post('partners/store', 'PartnersController@store')->name('partners.store')->middleware('noLocalPartnersForOdoo');
                        Route::get('partners/{partner}/edit', 'PartnersController@edit')->name('partners.edit');
                        Route::put('partners/{partner}/update', 'PartnersController@update')->name('partners.update');
                        Route::delete('partners/{partner}/delete', 'PartnersController@destroy')->name('partners.destroy');

                        Route::get('business-sectors', 'BusinessSectorsController@index')->name('business.sectors.index');
                        Route::post('business-sectors/store', 'BusinessSectorsController@store')->name('business.sectors.store');
                        Route::put('business-sectors/{businessSector}/update', 'BusinessSectorsController@update')->name('business.sectors.update');
                        Route::delete('business-sectors/{businessSector}/delete', 'BusinessSectorsController@destroy')->name('business.sectors.destroy');
                    
                    
                        Route::get('business-units', 'BusinessUnitsController@index')->name('business.units.index');
                        Route::post('business-units/store', 'BusinessUnitsController@store')->name('business.units.store');
                        Route::put('business-units/{businessUnit}/update', 'BusinessUnitsController@update')->name('business.units.update');
                        Route::delete('business-units/{businessUnit}/delete', 'BusinessUnitsController@destroy')->name('business.units.destroy');
                    
                    
                        Route::get('sales-channels', 'SalesChannelsController@index')->name('sales.channels.index');
                        Route::post('sales-channels/store', 'SalesChannelsController@store')->name('sales.channels.store');
                        Route::put('sales-channels/{salesChannel}/update', 'SalesChannelsController@update')->name('sales.channels.update');
                        Route::delete('sales-channels/{salesChannel}/delete', 'SalesChannelsController@destroy')->name('sales.channels.destroy');
                    
                    
                    
                                        
                        Route::get('sales-persons', 'SalesPersonsController@index')->name('sales.persons.index');
                        Route::post('sales-persons/store', 'SalesPersonsController@store')->name('sales.persons.store');
                        Route::put('sales-persons/{salesPerson}/update', 'SalesPersonsController@update')->name('sales.persons.update');
                        Route::delete('sales-persons/{salesPerson}/delete', 'SalesPersonsController@destroy')->name('sales.persons.destroy');
                    
                    
                    
                        Route::get('branches', 'BranchesController@index')->name('branches.index');
                        Route::get('branches/create', 'BranchesController@create')->name('branches.create');
                        Route::post('branches/store', 'BranchesController@store')->name('branches.store');
                        Route::get('branches/{branch}/edit', 'BranchesController@edit')->name('branches.edit');
                        Route::put('branches/{branch}/update', 'BranchesController@update')->name('branches.update');
                        Route::delete('branches/{branch}/delete', 'BranchesController@destroy')->name('branches.destroy');
                        Route::get('get-branches-from-currency', 'BranchesController@getBranchesForCurrency')->name('get.branch.based.on.currency');
                    
                    
                        Route::get('deductions', 'DeductionsController@index')->name('deductions.index');
                        Route::post('deductions/store', 'DeductionsController@store')->name('deductions.store');
                        Route::put('deductions/{deduction}/update', 'DeductionsController@update')->name('deductions.update');
                        Route::delete('deductions/{deduction}/delete', 'DeductionsController@destroy')->name('deductions.destroy');
                    
                    
                    });
                 
                 
                 
                 
                    Route::get('lc-settlement-internal-money-transfers', 'LcSettlementInternalMoneyTransferController@index')->name('lc-settlement-internal-money-transfers.index');
                    Route::get('lc-settlement-internal-money-transfers/create', 'LcSettlementInternalMoneyTransferController@create')->name('lc-settlement-internal-money-transfers.create');
                    Route::post('lc-settlement-internal-money-transfers/store', 'LcSettlementInternalMoneyTransferController@store')->name('lc-settlement-internal-money-transfers.store');
                    Route::get('lc-settlement-internal-money-transfers/{lc_settlement_internal_transfer}/edit', 'LcSettlementInternalMoneyTransferController@edit')->name('lc-settlement-internal-money-transfers.edit');
                    Route::put('lc-settlement-internal-money-transfers/{lc_settlement_internal_transfer}/update', 'LcSettlementInternalMoneyTransferController@update')->name('lc-settlement-internal-money-transfers.update');
                    Route::delete('lc-settlement-internal-money-transfers/{lc_settlement_internal_transfer}/delete', 'LcSettlementInternalMoneyTransferController@destroy')->name('lc-settlement-internal-money-transfers.destroy');
                    /**
                     * Client-requested (2026-08-18): pending bank-financed LC
                     * settlements now live on the same index page, keyed by the
                     * LC Issuance itself rather than an existing transfer row —
                     * see LcSettlementInternalMoneyTransferController's class
                     * docblock for the full picture.
                     */
                    Route::get('lc-settlement-internal-money-transfers/{letterOfCreditIssuance}/settle-data', 'LcSettlementInternalMoneyTransferController@getSettleData')->name('lc-settlement-internal-money-transfers.settle-data');
                    Route::post('lc-settlement-internal-money-transfers/{letterOfCreditIssuance}/settle', 'LcSettlementInternalMoneyTransferController@settle')->name('lc-settlement-internal-money-transfers.settle');
                    Route::post('lc-settlement-internal-money-transfers/{letterOfCreditIssuance}/reset', 'LcSettlementInternalMoneyTransferController@reset')->name('lc-settlement-internal-money-transfers.reset');
                 
                 
                 
                 
                 
                 
                 
                 
                    Route::get('internal-money-transfers', 'InternalMoneyTransferController@index')->name('internal-money-transfers.index');
                    Route::get('internal-money-transfers/{type}/create', 'InternalMoneyTransferController@create')->name('internal-money-transfers.create');
                    Route::post('internal-money-transfers/{type}/store', 'InternalMoneyTransferController@store')->name('internal-money-transfers.store');
                    Route::get('internal-money-transfers/{type}/{internal_money_transfer}/edit', 'InternalMoneyTransferController@edit')->name('internal-money-transfers.edit');
                    // نسخ تحويل موجود في فورمة إنشاء جديدة
                    Route::get('internal-money-transfers/{type}/{internal_money_transfer}/copy', 'InternalMoneyTransferController@copy')->name('internal-money-transfers.copy');
                    Route::get('internal-money-transfers/{type}/{internal_money_transfer}/print', 'InternalMoneyTransferController@print')->name('internal-money-transfers.print');
                    Route::put('internal-money-transfers/{type}/{internal_money_transfer}/update', 'InternalMoneyTransferController@update')->name('internal-money-transfers.update');
                    Route::delete('internal-money-transfers/{type}/{internal_money_transfer}/delete', 'InternalMoneyTransferController@destroy')->name('internal-money-transfers.destroy');
                 
                 
                    /**
                     * * المصروفات النقدية المتعددة — شاشة مستقلة عن
                     * * المصروفات العادية ، و بتختفي لو الشركة على أودو
                     */
                    Route::get('multiple-cash-expenses', 'MultipleCashExpenseController@index')->name('multiple-cash-expenses.index');
                    Route::get('multiple-cash-expenses/create', 'MultipleCashExpenseController@create')->name('multiple-cash-expenses.create');
                    Route::post('multiple-cash-expenses/store', 'MultipleCashExpenseController@store')->name('multiple-cash-expenses.store');
                    Route::get('multiple-cash-expenses/{multiple_cash_expense}/edit', 'MultipleCashExpenseController@edit')->name('multiple-cash-expenses.edit');
                    Route::put('multiple-cash-expenses/{multiple_cash_expense}/update', 'MultipleCashExpenseController@update')->name('multiple-cash-expenses.update');
                    Route::delete('multiple-cash-expenses/{multiple_cash_expense}/delete', 'MultipleCashExpenseController@destroy')->name('multiple-cash-expenses.destroy');
                    Route::get('buy-or-sell-currencies', 'BuyOrSellCurrenciesController@index')->name('buy-or-sell-currencies.index');
                    Route::get('buy-or-sell-currencies/create', 'BuyOrSellCurrenciesController@create')->name('buy-or-sell-currencies.create');
                    Route::post('buy-or-sell-currencies/store', 'BuyOrSellCurrenciesController@store')->name('buy-or-sell-currencies.store');
                    Route::get('buy-or-sell-currencies/{buy_or_sell_currency}/edit', 'BuyOrSellCurrenciesController@edit')->name('buy-or-sell-currencies.edit');
                    // نسخ عملية موجودة في فورمة إنشاء جديدة
                    Route::get('buy-or-sell-currencies/{buy_or_sell_currency}/copy', 'BuyOrSellCurrenciesController@copy')->name('buy-or-sell-currencies.copy');
                    Route::get('buy-or-sell-currencies/{buy_or_sell_currency}/print', 'BuyOrSellCurrenciesController@print')->name('buy-or-sell-currencies.print');
                    Route::put('buy-or-sell-currencies/{buy_or_sell_currency}/update', 'BuyOrSellCurrenciesController@update')->name('buy-or-sell-currencies.update');
                    Route::delete('buy-or-sell-currencies/{buy_or_sell_currency}/delete', 'BuyOrSellCurrenciesController@destroy')->name('buy-or-sell-currencies.destroy');
                 
                 
                 
        
                 
                 
                    //  Route::get('internal-money-');
                 
                    //  Route::resource('contracts', 'ContractsController');
                    Route::post('store-po-allocation', 'ContractsController@storePoAllocations')->name('store.po.allocations');
                    Route::get('contracts/{type}', 'ContractsController@index')->name('contracts.index');
                    Route::get('contracts/create/{type}', 'ContractsController@create')->name('contracts.create');
                    Route::post('contracts/{type}', 'ContractsController@store')->name('contracts.store');
                    Route::get('contracts/{contract}/edit/{type}', 'ContractsController@edit')->name('contracts.edit');
                    Route::put('contracts/{contract}/{type}', 'ContractsController@update')->name('contracts.update');
                    Route::delete('contracts/{contract}/{type}', 'ContractsController@destroy')->name('contracts.destroy');
                    Route::get('get-contracts-for-customer-or-supplier', 'ContractsController@getContractsForCustomerOrSupplier')->name('get.contracts.for.customer.or.supplier');
                    Route::get('generate-contract-code/{type}', 'ContractsController@generateRandomCode')->name('generate.unique.rondom.contract.code');
                    Route::get('financial-institutions/js-update-contracts-based-on-customer', 'ContractsController@updateContractsBasedOnCustomer')->name('update.contracts.based.on.customer');
                    Route::get('financial-institutions/js-update-sales-orders-based-on-contract', 'ContractsController@updateSalesOrdersBasedOnContract')->name('update.sales.orders.based.on.contract');
                    Route::get('financial-institutions/js-update-purchase-orders-based-on-contract', 'ContractsController@updatePurchaseOrdersBasedOnContract')->name('update.purchase.orders.based.on.contract');
                    Route::get('financial-institutions/get-lc-issuance-based-of-financial-institution', 'FinancialInstitutionController@getLcIssuanceBasedOnFinancialInstitution')->name('update.lc.issuance.based.on.financial.institution');
                 
                 
                    //
                 
                    Route::get('expense-category', 'CashExpenseCategoryController@index')->name('cash.expense.category.index');
                    Route::get('expense-category/create', 'CashExpenseCategoryController@create')->name('cash.expense.category.create');
                    Route::post('expense-category', 'CashExpenseCategoryController@store')->name('cash.expense.category.store');
                    Route::get('expense-category/{cashExpenseCategory}/edit', 'CashExpenseCategoryController@edit')->name('cash.expense.category.edit');
                    Route::put('expense-category/{cashExpenseCategory}', 'CashExpenseCategoryController@update')->name('cash.expense.category.update');
                    Route::delete('expense-category/{cashExpenseCategory}', 'CashExpenseCategoryController@destroy')->name('cash.expense.category.destroy');
                    Route::get('update-expense-category-name-based-on-expense-category-category', 'CashExpenseCategoryController@updateExpenseCategoryNameBasedOnCategory')->name('update.expense.category.name.based.on.category');
                    //
                    Route::get('notifications/{type}', 'NotificationsController@index')->name('view.notifications');
                    Route::get('notifications-detail/{type}', 'NotificationsController@detail')->name('notifications.detail');
                    Route::resource('notifications-settings', 'NotificationSettingsController')->only(['index', 'store']);
                    Route::resource('odoo-settings', 'OdooSettingController')->only(['index', 'store']);
                    Route::get('mark-notifications-as-read', 'NotificationSettingsController@markAsRead')->name('mark.notifications.as.read');

                    Route::get('adjust-due-dates/{modelId}/{modelType}', 'AdjustedDueDateHistoriesController@index')->name('adjust.due.dates');
                    Route::post('adjust-due-dates/{modelId}/{modelType}', 'AdjustedDueDateHistoriesController@store')->name('store.adjust.due.dates');
                    Route::get('adjust-due-dates/edit/{modelId}/{modelType}/{dueDateHistory}', 'AdjustedDueDateHistoriesController@edit')->name('edit.adjust.due.dates');
                    Route::patch('adjust-due-dates/edit/{modelId}/{modelType}/{dueDateHistory}', 'AdjustedDueDateHistoriesController@update')->name('update.adjust.due.dates');
                    Route::delete('delete-adjust-due-dates/edit/{modelId}/{modelType}/{dueDateHistory}', 'AdjustedDueDateHistoriesController@destroy')->name('delete.adjust.due.dates');
                 
                 
                 
                    //  Route::get('adjust-due-dates/{modelId}/{modelType}', 'AdjustedDueDateHistoriesController@index')->name('adjust.due.dates');
                    //  Route::post('adjust-due-dates/{modelId}/{modelType}', 'AdjustedDueDateHistoriesController@store')->name('store.adjust.due.dates');
                    //  Route::get('adjust-due-dates/edit/{modelId}/{modelType}/{dueDateHistory}', 'AdjustedDueDateHistoriesController@edit')->name('edit.adjust.due.dates');
                    Route::patch('invoice-deductions/edit/{modelId}/{modelType}', 'InvoiceDeductionsController@update')->name('update.invoice.deductions');
                    //  Route::delete('delete-invoice-deductions/edit/{modelId}/{modelType}', 'InvoiceDeductionsController@destroy')->name('delete.invoice.deductions');
                 

                 

                    Route::get('foreign-exchange-rate', 'ForeignExchangeRateController@index')->name('view.foreign.exchange.rate');
                    Route::post('foreign-exchange-rate', 'ForeignExchangeRateController@store')->name('store.foreign.exchange.rate');
                    Route::get('foreign-exchange-rate/edit/{foreignExchangeRate}', 'ForeignExchangeRateController@edit')->name('edit.foreign.exchange.rate');
                    Route::patch('foreign-exchange-rate/edit/{foreignExchangeRate}', 'ForeignExchangeRateController@update')->name('update.foreign.exchange.rate');
                    Route::delete('delete-foreign-exchange-rate/edit/{foreignExchangeRate}', 'ForeignExchangeRateController@destroy')->name('delete.foreign.exchange.rate');



                    Route::get('financial-institutions/{financialInstitution}/full-secured-overdraft', 'FullySecuredOverdraftController@index')->name('view.fully.secured.overdraft');
                    Route::get('financial-institutions/{financialInstitution}/full-secured-overdraft/create', 'FullySecuredOverdraftController@create')->name('create.fully.secured.overdraft');
                    Route::post('financial-institutions/{financialInstitution}/full-secured-overdraft/create', 'FullySecuredOverdraftController@store')->name('store.fully.secured.overdraft');
                    Route::get('financial-institutions/{financialInstitution}/full-secured-overdraft/edit/{fullySecuredOverdraft}', 'FullySecuredOverdraftController@edit')->name('edit.fully.secured.overdraft');
                    Route::put('financial-institutions/{financialInstitution}/full-secured-overdraft/update/{fullySecuredOverdraft}', 'FullySecuredOverdraftController@update')->name('update.fully.secured.overdraft');
                    Route::delete('financial-institutions/{financialInstitution}/full-secured-overdraft/delete/{fullySecuredOverdraft}', 'FullySecuredOverdraftController@destroy')->name('delete.fully.secured.overdraft');
                    Route::post('financial-institutions/{financialInstitution}/full-secured-overdraft/renew/{fullySecuredOverdraft}', 'FullySecuredOverdraftController@renew')->name('fully-secured-overdraft.renew');
                    Route::delete('financial-institutions/{financialInstitution}/full-secured-overdraft/renew/{fullySecuredOverdraft}', 'FullySecuredOverdraftController@deleteRenewal')->name('fully-secured-overdraft.delete-renewal');
                
                    Route::post('financial-institutions/{financialInstitution}/fully-secured-overdraft/apply-rate/{fullySecuredOverdraft}', 'FullySecuredOverdraftController@applyRate')->name('fully-secured-overdraft-apply.rates');
                    Route::post('financial-institutions/{financialInstitution}/fully-secured-overdraft/edit-rates/{rate}', 'FullySecuredOverdraftController@editRate')->name('fully-secured-overdraft-edit-rates');
                    Route::delete('financial-institutions/{financialInstitution}/fully-secured-overdraft/delete-rates/{rate}', 'FullySecuredOverdraftController@deleteRate')->name('fully-secured-overdraft-delete-rate');
                 
                 
                 
                 
                    Route::get('financial-institutions/{financialInstitution}/clean-overdraft', 'CleanOverdraftController@index')->name('view.clean.overdraft');
                    Route::get('financial-institutions/{financialInstitution}/clean-overdraft/create', 'CleanOverdraftController@create')->name('create.clean.overdraft');
                    Route::post('financial-institutions/{financialInstitution}/clean-overdraft/create', 'CleanOverdraftController@store')->name('store.clean.overdraft');
                    Route::get('financial-institutions/{financialInstitution}/clean-overdraft/edit/{cleanOverdraft}', 'CleanOverdraftController@edit')->name('edit.clean.overdraft');
                    Route::put('financial-institutions/{financialInstitution}/clean-overdraft/update/{cleanOverdraft}', 'CleanOverdraftController@update')->name('update.clean.overdraft');
                    Route::delete('financial-institutions/{financialInstitution}/clean-overdraft/delete/{cleanOverdraft}', 'CleanOverdraftController@destroy')->name('delete.clean.overdraft');
                    Route::post('financial-institutions/{financialInstitution}/clean-overdraft/renew/{cleanOverdraft}', 'CleanOverdraftController@renew')->name('clean-overdraft.renew');
                    Route::delete('financial-institutions/{financialInstitution}/clean-overdraft/renew/{cleanOverdraft}', 'CleanOverdraftController@deleteRenewal')->name('clean-overdraft.delete-renewal');
                    Route::post('financial-institutions/{financialInstitution}/clean-overdraft/apply-rate/{cleanOverdraft}', 'CleanOverdraftController@applyRate')->name('clean-overdraft-apply.rates');
                    Route::post('financial-institutions/{financialInstitution}/clean-overdraft/edit-rates/{rate}', 'CleanOverdraftController@editRate')->name('clean-overdraft-edit-rates');
                    Route::delete('financial-institutions/{financialInstitution}/clean-overdraft/delete-rates/{rate}', 'CleanOverdraftController@deleteRate')->name('clean-overdraft-delete-rate');
                 
					Route::any('salesGatheringImport/last-upload-failed/{model}', 'SalesGatheringTestController@lastUploadFailed')->name('last.upload.failed');

                    Route::get('financial-institutions/{financialInstitution}/medium-term-loan', 'MediumTermLoanController@index')->name('loans.index');
                    Route::get('financial-institutions/{financialInstitution}/medium-term-loan/create', 'MediumTermLoanController@create')->name('loans.create');
                    Route::post('financial-institutions/{financialInstitution}/medium-term-loan/store', 'MediumTermLoanController@store')->name('loans.store');
                    Route::get('financial-institutions/{financialInstitution}/medium-term-loan/{mediumTermLoan}/statement', 'MediumTermLoanController@statement')->name('loans.statement');
                    Route::get('financial-institutions/{financialInstitution}/medium-term-loan/{mediumTermLoan}/statement/print', 'MediumTermLoanController@printStatement')->name('loans.statement.print');
                    Route::get('financial-institutions/{financialInstitution}/medium-term-loan/{mediumTermLoan}/edit', 'MediumTermLoanController@edit')->name('loans.edit');
                    Route::put('financial-institutions/{financialInstitution}/medium-term-loan/{mediumTermLoan}/update', 'MediumTermLoanController@update')->name('loans.update');
                    Route::delete('financial-institutions/{financialInstitution}/medium-term-loan/{mediumTermLoan}/delete', 'MediumTermLoanController@destroy')->name('loans.destroy');
                    Route::delete('financial-institutions/{financialInstitution}/medium-term-loan/{mediumTermLoan}/schedule', 'MediumTermLoanController@destroySchedule')->name('loans.schedule.destroy');
                    Route::post('financial-institutions/{financialInstitution}/medium-term-loan/{mediumTermLoan}/early-settlement', 'MediumTermLoanController@storeEarlySettlement')->name('loans.early.settlement.store');
                    Route::patch('financial-institutions/{financialInstitution}/medium-term-loan/{mediumTermLoan}/early-settlement', 'MediumTermLoanController@updateEarlySettlement')->name('loans.early.settlement.update');
                    Route::delete('financial-institutions/{financialInstitution}/medium-term-loan/{mediumTermLoan}/early-settlement', 'MediumTermLoanController@destroyEarlySettlement')->name('loans.early.settlement.destroy');
                 
                 
                
                 
                 
                    Route::get('loan-schedule-settlement/{loanSchedule}', 'MediumTermLoanController@viewLoanScheduleSettlement')->name('view.loan.schedule.settlements');
                    Route::post('loan-schedule-settlements/{loanSchedule}', 'MediumTermLoanController@storeLoanScheduleSettlement')->name('store.loan.schedule.settlements');
                    Route::get('edit-loan-schedule-settlement/{loanScheduleSettlement}', 'MediumTermLoanController@editLoanScheduleSettlement')->name('edit.loan.schedule.settlements');
                    Route::patch('loan-schedule-settlements/{loanScheduleSettlement}', 'MediumTermLoanController@updateLoanScheduleSettlement')->name('update.loan.schedule.settlements');
                    Route::delete('delete-loan-schedule-settlement/{loanScheduleSettlement}', 'MediumTermLoanController@deleteLoanScheduleSettlement')->name('delete.loan.schedule.settlements');

                    Route::get('contract-loan-schedule/account-numbers', 'ContractLoanScheduleController@getAccountNumbersForDraweeBank')->name('contract.loan.schedule.account.numbers');
                    Route::get('contract-loan-schedule-settlement/{contractLoanSchedule}', 'ContractLoanScheduleController@viewSettlement')->name('view.contract.loan.schedule.settlements');
                    Route::post('contract-loan-schedule/{contractLoanSchedule}/mark-as-paid', 'ContractLoanScheduleController@markAsPaid')->name('contract.loan.schedule.mark.as.paid');
                    Route::post('contract-loan-schedule/{contractLoanSchedule}/unmark-as-paid', 'ContractLoanScheduleController@unmarkAsPaid')->name('contract.loan.schedule.unmark.as.paid');
                    Route::delete('delete-contract-loan-schedule-settlement/{contractLoanScheduleSettlement}', 'ContractLoanScheduleController@deleteSettlement')->name('delete.contract.loan.schedule.settlements');

                    Route::get('medium-term-loan-report', 'MediumTermLoanController@refreshReport')->name('refresh.medium.term.loan.report'); // ajax
                    Route::get('get-medium-term-loan-for-financial-institution', 'MediumTermLoanController@getMediumTermLoanForFinancialInstitution')->name('get.medium.term.loan.for.financial.institution');
                 

                    Route::get('financial-institutions/{financialInstitution}/overdraft-against-commercial-paper', 'OverdraftAgainstCommercialPaperController@index')->name('view.overdraft.against.commercial.paper');
                    Route::get('financial-institutions/{financialInstitution}/overdraft-against-commercial-paper/create', 'OverdraftAgainstCommercialPaperController@create')->name('create.overdraft.against.commercial.paper');
                    Route::post('financial-institutions/{financialInstitution}/overdraft-against-commercial-paper/create', 'OverdraftAgainstCommercialPaperController@store')->name('store.overdraft.against.commercial.paper');
                    Route::get('financial-institutions/{financialInstitution}/overdraft-against-commercial-paper/edit/{overdraftAgainstCommercialPaper}', 'OverdraftAgainstCommercialPaperController@edit')->name('edit.overdraft.against.commercial.paper');
                    Route::put('financial-institutions/{financialInstitution}/overdraft-against-commercial-paper/update/{overdraftAgainstCommercialPaper}', 'OverdraftAgainstCommercialPaperController@update')->name('update.overdraft.against.commercial.paper');
                    Route::delete('financial-institutions/{financialInstitution}/overdraft-against-commercial-paper/delete/{overdraftAgainstCommercialPaper}', 'OverdraftAgainstCommercialPaperController@destroy')->name('delete.overdraft.against.commercial.paper');
                    Route::post('financial-institutions/{financialInstitution}/overdraft-against-commercial-paper/renew/{overdraftAgainstCommercialPaper}', 'OverdraftAgainstCommercialPaperController@renew')->name('overdraft-against-commercial-paper.renew');
                    Route::delete('financial-institutions/{financialInstitution}/overdraft-against-commercial-paper/renew/{overdraftAgainstCommercialPaper}', 'OverdraftAgainstCommercialPaperController@deleteRenewal')->name('overdraft-against-commercial-paper.delete-renewal');
                 
                    Route::post('financial-institutions/{financialInstitution}/overdraft-against-commercial-paper/apply-rate/{overdraftAgainstCommercialPaper}', 'OverdraftAgainstCommercialPaperController@applyRate')->name('overdraft-against-commercial-paper-apply.rates');
                    Route::post('financial-institutions/{financialInstitution}/overdraft-against-commercial-paper/edit-rates/{rate}', 'OverdraftAgainstCommercialPaperController@editRate')->name('overdraft-against-commercial-paper-edit-rates');
                    Route::delete('financial-institutions/{financialInstitution}/overdraft-against-commercial-paper/delete-rates/{rate}', 'OverdraftAgainstCommercialPaperController@deleteRate')->name('overdraft-against-commercial-paper-delete-rate');
                 
                 
                 
                    Route::get('financial-institutions/{financialInstitution}/overdraft-against-assignment-of-contract', 'OverdraftAgainstAssignmentOfContractController@index')->name('view.overdraft.against.assignment.of.contract');
                    Route::get('financial-institutions/{financialInstitution}/overdraft-against-assignment-of-contract/create', 'OverdraftAgainstAssignmentOfContractController@create')->name('create.overdraft.against.assignment.of.contract');
                    Route::post('financial-institutions/{financialInstitution}/overdraft-against-assignment-of-contract/create', 'OverdraftAgainstAssignmentOfContractController@store')->name('store.overdraft.against.assignment.of.contract');
                    Route::get('financial-institutions/{financialInstitution}/overdraft-against-assignment-of-contract/edit/{odAgainstAssignmentOfContract}', 'OverdraftAgainstAssignmentOfContractController@edit')->name('edit.overdraft.against.assignment.of.contract');
                    Route::put('financial-institutions/{financialInstitution}/overdraft-against-assignment-of-contract/update/{odAgainstAssignmentOfContract}', 'OverdraftAgainstAssignmentOfContractController@update')->name('update.overdraft.against.assignment.of.contract');
                    Route::delete('financial-institutions/{financialInstitution}/overdraft-against-assignment-of-contract/delete/{odAgainstAssignmentOfContract}', 'OverdraftAgainstAssignmentOfContractController@destroy')->name('delete.overdraft.against.assignment.of.contract');
                    Route::post('financial-institutions/{financialInstitution}/overdraft-against-assignment-of-contract/renew/{odAgainstAssignmentOfContract}', 'OverdraftAgainstAssignmentOfContractController@renew')->name('overdraft-against-assignment-of-contract.renew');
                    Route::delete('financial-institutions/{financialInstitution}/overdraft-against-assignment-of-contract/renew/{odAgainstAssignmentOfContract}', 'OverdraftAgainstAssignmentOfContractController@deleteRenewal')->name('overdraft-against-assignment-of-contract.delete-renewal');
                 
                    Route::post('financial-institutions/{financialInstitution}/overdraft-against-assignment-of-contract/lending-information/{odAgainstAssignmentOfContract}', 'OverdraftAgainstAssignmentOfContractController@applyLendingInformation')->name('lending.information.apply.for.against.assignment.of.contract');
                    Route::post('financial-institutions/{financialInstitution}/overdraft-against-assignment-of-contract/edit-lending-information/{lendingInformation}', 'OverdraftAgainstAssignmentOfContractController@editLendingInformation')->name('lending.information.edit.for.against.assignment.of.contract');
                    Route::delete('financial-institutions/{financialInstitution}/overdraft-against-assignment-of-contract/delete-lending-information/{lendingInformation}', 'OverdraftAgainstAssignmentOfContractController@deleteLendingInformation')->name('lending.information.delete.for.against.assignment.of.contract');
                    Route::get('financial-institutions/{financialInstitution}/overdraft-against-assignment-of-contract/apply-against-lending/{lendingInformation}', 'OverdraftAgainstAssignmentOfContractController@applyAgainstLending')->name('apply.against.lending');
                    Route::put('contract/{contract}/{type}/mark-as-finished', 'ContractsController@markAsFinished')->name('contract.mark.as.finished');
                    Route::put('contract/{contract}/{type}/mark-as-running', 'ContractsController@markAsRunning')->name('contract.mark.as.running');
                    Route::put('contract/{contract}/{type}/mark-as-running-and-against', 'ContractsController@markAsRunningAndAgainst')->name('contract.mark.as.running.and.against');
                 
                 
                    Route::post('financial-institutions/{financialInstitution}/overdraft-against-assignment-of-contract/apply-rate/{odAgainstAssignmentOfContract}', 'OverdraftAgainstAssignmentOfContractController@applyRate')->name('overdraft-against-assignment-of-contract-apply.rates');
                    Route::post('financial-institutions/{financialInstitution}/overdraft-against-assignment-of-contract/edit-rates/{rate}', 'OverdraftAgainstAssignmentOfContractController@editRate')->name('overdraft-against-assignment-of-contract-edit-rates');
                    Route::delete('financial-institutions/{financialInstitution}/overdraft-against-assignment-of-contract/delete-rates/{rate}', 'OverdraftAgainstAssignmentOfContractController@deleteRate')->name('overdraft-against-assignment-of-contract-delete-rate');
                 
                    /**
                     * * start certificates of deposit
                     */

                    Route::get('financial-institutions/{financialInstitution}/certificates-of-deposit', 'CertificatesOfDepositsController@index')->name('view.certificates.of.deposit');
                    Route::get('financial-institutions/{financialInstitution}/certificates-of-deposit/create', 'CertificatesOfDepositsController@create')->name('create.certificates.of.deposit');
                    Route::post('financial-institutions/{financialInstitution}/certificates-of-deposit/create', 'CertificatesOfDepositsController@store')->name('store.certificates.of.deposit');
                    Route::get('financial-institutions/{financialInstitution}/certificates-of-deposit/edit/{certificatesOfDeposit}', 'CertificatesOfDepositsController@edit')->name('edit.certificates.of.deposit');
                    Route::put('financial-institutions/{financialInstitution}/certificates-of-deposit/update/{certificatesOfDeposit}', 'CertificatesOfDepositsController@update')->name('update.certificates.of.deposit');
                    Route::delete('financial-institutions/{financialInstitution}/certificates-of-deposit/delete/{certificatesOfDeposit}', 'CertificatesOfDepositsController@destroy')->name('delete.certificates.of.deposit');
                    Route::post('financial-institutions/{financialInstitution}/certificates-of-deposit/apply-deposit/{certificatesOfDeposit}', 'CertificatesOfDepositsController@applyDeposit')->name('apply.deposit.to.certificate.of.deposit');
                    Route::post('financial-institutions/{financialInstitution}/certificates-of-deposit/apply-break/{certificatesOfDeposit}', 'CertificatesOfDepositsController@applyBreak')->name('apply.break.to.certificate.of.deposit');
                    Route::post('financial-institutions/{financialInstitution}/certificates-of-deposit/reverse-deposit/{certificatesOfDeposit}', 'CertificatesOfDepositsController@reverseDeposit')->name('reverse.deposit.to.certificate.of.deposit');
                    Route::post('financial-institutions/{financialInstitution}/certificates-of-deposit/reverse-broken/{certificatesOfDeposit}', 'CertificatesOfDepositsController@reverseBroken')->name('reverse.broken.to.certificate.of.deposit');
                    
                    Route::post('financial-institutions/{financialInstitution}/certificates-of-deposit/apply-period-interest/{certificatesOfDeposit}', 'CertificatesOfDepositsController@applyPeriodInterest')->name('apply.period.interest.to.certificates.of.deposit');
                    Route::get('financial-institutions/{financialInstitution}/certificates-of-deposit/view-period-interests/{certificatesOfDeposit}', 'CertificatesOfDepositsController@viewPeriodInterest')->name('view.period.interest.to.certificates.of.deposit');
                    Route::delete('financial-institutions/{financialInstitution}/certificates-of-deposit/delete-period-interests/{certificatesOfDeposit}/{currentAccountBankStatement}', 'CertificatesOfDepositsController@deletePeriodInterest')->name('delete.period.interest.to.certificates.of.deposit');
                     
                    /**
                     * * end certificates of deposit
                     */





                    /**
                     * * start time of deposit
                     */

                    Route::get('financial-institutions/{financialInstitution}/time-of-deposit', 'TimeOfDepositsController@index')->name('view.time.of.deposit');
                    Route::get('financial-institutions/{financialInstitution}/time-of-deposit/create', 'TimeOfDepositsController@create')->name('create.time.of.deposit');
                    Route::post('financial-institutions/{financialInstitution}/time-of-deposit/create', 'TimeOfDepositsController@store')->name('store.time.of.deposit');
                    Route::get('financial-institutions/{financialInstitution}/time-of-deposit/edit/{timeOfDeposit}', 'TimeOfDepositsController@edit')->name('edit.time.of.deposit');
                    Route::put('financial-institutions/{financialInstitution}/time-of-deposit/update/{timeOfDeposit}', 'TimeOfDepositsController@update')->name('update.time.of.deposit');
                    Route::delete('financial-institutions/{financialInstitution}/time-of-deposit/delete/{timeOfDeposit}', 'TimeOfDepositsController@destroy')->name('delete.time.of.deposit');
                    Route::post('financial-institutions/{financialInstitution}/time-of-deposit/apply-deposit/{timeOfDeposit}', 'TimeOfDepositsController@applyDeposit')->name('apply.deposit.to.time.of.deposit');
                    Route::post('financial-institutions/{financialInstitution}/time-of-deposit/apply-period-interest/{timeOfDeposit}', 'TimeOfDepositsController@applyPeriodInterest')->name('apply.period.interest.to.time.of.deposit');
                    Route::get('financial-institutions/{financialInstitution}/time-of-deposit/view-period-interests/{timeOfDeposit}', 'TimeOfDepositsController@viewPeriodInterest')->name('view.period.interest.to.time.of.deposit');
                    Route::delete('financial-institutions/{financialInstitution}/time-of-deposit/delete-period-interests/{timeOfDeposit}/{currentAccountBankStatement}', 'TimeOfDepositsController@deletePeriodInterest')->name('delete.period.interest.to.time.of.deposit');
                    Route::post('financial-institutions/{financialInstitution}/time-of-deposit/apply-break/{timeOfDeposit}', 'TimeOfDepositsController@applyBreak')->name('apply.break.to.time.of.deposit');
                    Route::post('financial-institutions/{financialInstitution}/time-of-deposit/reverse-deposit/{timeOfDeposit}', 'TimeOfDepositsController@reverseDeposit')->name('reverse.deposit.to.time.of.deposit');
                    Route::post('financial-institutions/{financialInstitution}/time-of-deposit/reverse-broken/{timeOfDeposit}', 'TimeOfDepositsController@reverseBroken')->name('reverse.broken.to.time.of.deposit');

                     
                     
                     
                    Route::get('time-of-deposit-renewal-date/{timeOfDeposit}', 'TimeOfDepositRenewalDateController@index')->name('time.of.deposit.renewal.date');
                    Route::post('time-of-deposit-renewal-date/{timeOfDeposit}', 'TimeOfDepositRenewalDateController@store')->name('store.time.of.deposit.renewal.date');
                    Route::get('time-of-deposit-renewal-date/edit/{timeOfDeposit}/{TdRenewalDateHistory}', 'TimeOfDepositRenewalDateController@edit')->name('edit.time.of.deposit.renewal.date');
                    Route::patch('time-of-deposit-renewal-date/edit/{timeOfDeposit}/{TdRenewalDateHistory}', 'TimeOfDepositRenewalDateController@update')->name('update.time.of.deposit.renewal.date');
                    Route::delete('delete-time-of-deposit-renewal-date/{timeOfDeposit}/{TdRenewalDateHistory}', 'TimeOfDepositRenewalDateController@destroy')->name('delete.time.of.deposit.renewal.date');
                     
                     
                    /**
                     * * end time of deposit
                     */




                    Route::get('financial-institutions/{financialInstitution}/letter-of-guarantee-facility', 'LetterOfGuaranteeFacilityController@index')->name('view.letter.of.guarantee.facility');
                    Route::get('financial-institutions/{financialInstitution}/letter-of-guarantee-facility/create', 'LetterOfGuaranteeFacilityController@create')->name('create.letter.of.guarantee.facility');
                    Route::post('financial-institutions/{financialInstitution}/letter-of-guarantee-facility/create', 'LetterOfGuaranteeFacilityController@store')->name('store.letter.of.guarantee.facility');
                    Route::get('financial-institutions/{financialInstitution}/letter-of-guarantee-facility/edit/{letterOfGuaranteeFacility}', 'LetterOfGuaranteeFacilityController@edit')->name('edit.letter.of.guarantee.facility');
                    Route::put('financial-institutions/{financialInstitution}/letter-of-guarantee-facility/update/{letterOfGuaranteeFacility}', 'LetterOfGuaranteeFacilityController@update')->name('update.letter.of.guarantee.facility');
                    Route::delete('financial-institutions/{financialInstitution}/letter-of-guarantee-facility/delete/{letterOfGuaranteeFacility}', 'LetterOfGuaranteeFacilityController@destroy')->name('delete.letter.of.guarantee.facility');
                    Route::post('financial-institutions/{financialInstitution}/letter-of-guarantee-facility/renew/{letterOfGuaranteeFacility}', 'LetterOfGuaranteeFacilityController@renew')->name('letter-of-guarantee-facility.renew');
                    Route::delete('financial-institutions/{financialInstitution}/letter-of-guarantee-facility/renew/{letterOfGuaranteeFacility}', 'LetterOfGuaranteeFacilityController@deleteRenewal')->name('letter-of-guarantee-facility.delete-renewal');
                    Route::get('financial-institutions/update-outstanding-balance-and-limits', 'LetterOfGuaranteeFacilityController@updateOutstandingBalanceAndLimits')->name('update.letter.of.guarantee.outstanding.balance.and.limit');
                    Route::get('get-lg-facility-based-on-financial-institution', 'LetterOfGuaranteeFacilityController@getLgFacilityBasedOnFinancialInstitution')->name('get.lg.facility.based.on.financial.institution');
                    Route::get('letter-of-guarantee-issuance', 'LetterOfGuaranteeIssuanceController@index')->name('view.letter.of.guarantee.issuance');
                    Route::get('letter-of-guarantee-issuance-tab-data', 'LetterOfGuaranteeIssuanceController@tabData')->name('letter.of.guarantee.issuance.tab.data');
                    Route::get('letter-of-guarantee-issuance/create/{source}', 'LetterOfGuaranteeIssuanceController@create')->name('create.letter.of.guarantee.issuance');
                    Route::post('letter-of-guarantee-issuance/create/{source}', 'LetterOfGuaranteeIssuanceController@store')->name('store.letter.of.guarantee.issuance')->middleware('lgOdooUser');
                    Route::get('letter-of-guarantee-issuance/edit/{letterOfGuaranteeIssuance}/{source}', 'LetterOfGuaranteeIssuanceController@edit')->name('edit.letter.of.guarantee.issuance');
                    Route::put('letter-of-guarantee-issuance/update/{letterOfGuaranteeIssuance}/{source}', 'LetterOfGuaranteeIssuanceController@update')->name('update.letter.of.guarantee.issuance')->middleware('lgOdooUser');
                    Route::delete('letter-of-guarantee-issuance/delete/{letterOfGuaranteeIssuance}/{source}', 'LetterOfGuaranteeIssuanceController@destroy')->name('delete.letter.of.guarantee.issuance')->middleware('lgOdooUser');
                    Route::post('letter-of-guarantee-issuance/cancel/{letterOfGuaranteeIssuance}/{source}', 'LetterOfGuaranteeIssuanceController@cancel')->name('cancel.letter.of.guarantee.issuance')->middleware('lgOdooUser');
                    Route::post('letter-of-guarantee-issuance/apply-amount-to-be-decreased/{letterOfGuaranteeIssuance}/{source}', 'LetterOfGuaranteeIssuanceController@applyAmountToBeDecreased')->name('advanced.lg.payment.apply.amount.to.be.decreased')->middleware('lgOdooUser');
                    Route::post('letter-of-guarantee-issuance/edit-amount-to-be-decreased/{lgAdvancedPaymentHistory}/{source}', 'LetterOfGuaranteeIssuanceController@editAmountToBeDecreased')->name('advanced.lg.payment.edit.amount.to.be.decreased')->middleware('lgOdooUser');
                    Route::delete('letter-of-guarantee-issuance/delete-advanced-payment/{lgAdvancedPaymentHistory}', 'LetterOfGuaranteeIssuanceController@deleteAdvancedPayment')->name('delete.lg.advanced.payment')->middleware('lgOdooUser');
                    Route::post('letter-of-guarantee-issuance/back-to-running/{letterOfGuaranteeIssuance}/{source}', 'LetterOfGuaranteeIssuanceController@backToRunningStatus')->name('back.to.running.letter.of.guarantee.issuance')->middleware('lgOdooUser');
                    Route::get('letter-of-guarantee-issuance/template/{source}', 'LgIssuanceImportController@downloadTemplate')->name('download.letter.of.guarantee.issuance.template');
                    Route::post('letter-of-guarantee-issuance/import/{source}', 'LgIssuanceImportController@upload')->name('import.letter.of.guarantee.issuance')->middleware('lgOdooUser');
                    Route::get('letter-of-guarantee-issuance/import-status/{importRun}', 'LgIssuanceImportController@status')->name('status.letter.of.guarantee.issuance.import');
                    Route::get('letter-of-guarantee-issuance/import-errors/{importRun}', 'LgIssuanceImportController@errors')->name('errors.letter.of.guarantee.issuance.import');
                    
                                     
                    Route::get('letter-of-guarantee-issuance-renewal-date/{letterOfGuaranteeIssuance}', 'LetterOfGuaranteeIssuanceRenewalDateController@index')->name('letter.of.issuance.renewal.date');
                    Route::post('letter-of-guarantee-issuance-renewal-date/{letterOfGuaranteeIssuance}', 'LetterOfGuaranteeIssuanceRenewalDateController@store')->name('store.letter.of.issuance.renewal.date')->middleware('lgOdooUser');
                    Route::get('letter-of-guarantee-issuance-renewal-date/edit/{letterOfGuaranteeIssuance}/{LgRenewalDateHistory}', 'LetterOfGuaranteeIssuanceRenewalDateController@edit')->name('edit.letter.of.issuance.renewal.date');
                    Route::patch('letter-of-guarantee-issuance-renewal-date/edit/{letterOfGuaranteeIssuance}/{LgRenewalDateHistory}', 'LetterOfGuaranteeIssuanceRenewalDateController@update')->name('update.letter.of.issuance.renewal.date')->middleware('lgOdooUser');
                    Route::delete('delete-letter-of-guarantee-issuance-renewal-date/{letterOfGuaranteeIssuance}/{LgRenewalDateHistory}', 'LetterOfGuaranteeIssuanceRenewalDateController@destroy')->name('delete.letter.of.issuance.renewal.date')->middleware('lgOdooUser');
                 
                
                    
                    // letter of credit issuance
                    
                    Route::get('letter-of-credit-issuance', 'LetterOfCreditIssuanceController@index')->name('view.letter.of.credit.issuance');
                    Route::get('letter-of-credit-issuance/create/{source}', 'LetterOfCreditIssuanceController@create')->name('create.letter.of.credit.issuance');
                    Route::post('letter-of-credit-issuance/create/{source}', 'LetterOfCreditIssuanceController@store')->name('store.letter.of.credit.issuance');
                    Route::get('letter-of-credit-issuance/edit/{letterOfCreditIssuance}/{source}', 'LetterOfCreditIssuanceController@edit')->name('edit.letter.of.credit.issuance');
                    Route::put('letter-of-credit-issuance/update/{letterOfCreditIssuance}/{source}', 'LetterOfCreditIssuanceController@update')->name('update.letter.of.credit.issuance');
                    Route::delete('letter-of-credit-issuance/delete/{letterOfCreditIssuance}/{source}', 'LetterOfCreditIssuanceController@destroy')->name('delete.letter.of.credit.issuance');
                    Route::get('letter-of-credit-issuance/get-account-numbers-based-on-account-type/{accountType}/{currency}/{financialInstitutionId}', 'LetterOfCreditIssuanceController@getAccountNumbersForAccountType')->name('lc.get.account.numbers.for.account.type'); // ajax request
                    Route::post('letter-of-credit-issuance/cancel/{letterOfCreditIssuance}/{source}', 'LetterOfCreditIssuanceController@markAsPaid')->name('make.letter.of.credit.issuance.as.paid');
                    // Route::post('letter-of-credit-issuance/apply-amount-to-be-decreased/{letterOfCreditIssuance}/{source}', 'LetterOfCreditIssuanceController@applyAmountToBeDecreased')->name('advanced.lc.payment.apply.amount.to.be.decreased');
                    // Route::post('letter-of-credit-issuance/edit-amount-to-be-decreased/{lcAdvancedPaymentHistory}/{source}', 'LetterOfCreditIssuanceController@editAmountToBeDecreased')->name('advanced.lc.payment.edit.amount.to.be.decreased');
                    // Route::get('letter-of-credit-issuance/delete-advanced-payment/{lcAdvancedPaymentHistory}', 'LetterOfCreditIssuanceController@deleteAdvancedPayment')->name('delete.lc.advanced.payment');
                    Route::post('letter-of-credit-issuance/back-to-running/{letterOfCreditIssuance}/{source}', 'LetterOfCreditIssuanceController@backToRunningStatus')->name('back.to.running.letter.of.credit.issuance');
                    Route::get('financial-institutions/update-outstanding-balance-and-limits-for-lc', 'LetterOfCreditFacilityController@updateOutstandingBalanceAndLimits')->name('update.letter.of.credit.outstanding.balance.and.limit');
                    Route::get('get-lc-facility-based-on-financial-institution', 'LetterOfCreditFacilityController@getLcFacilityBasedOnFinancialInstitution')->name('get.lc.facility.based.on.financial.institution');

                    Route::post('letter-of-credit-issuance/apply-expense/{letterOfCreditIssuance}', 'LetterOfCreditIssuanceController@applyExpense')->name('apply.lc.issuance.expense');
                    Route::post('letter-of-credit-issuance/update-expense/{expense}', 'LetterOfCreditIssuanceController@updateExpense')->name('update.lc.issuance.expense');
                    Route::delete('letter-of-credit-issuance/delete-expense/{expense}', 'LetterOfCreditIssuanceController@deleteExpense')->name('delete.lc.issuance.expense');
                    Route::get('letter-of-credit-issuance-remaining-balance', 'LetterOfCreditIssuanceController@getRemainingBalance')->name('get.remaining.balance.lc.issuance');
                    
                    // end letter of credit issuance
                    
                    Route::get('financial-institutions/{financialInstitution}/letter-of-credit-facility', 'LetterOfCreditFacilityController@index')->name('view.letter.of.credit.facility');
                    Route::get('financial-institutions/{financialInstitution}/letter-of-credit-facility/create', 'LetterOfCreditFacilityController@create')->name('create.letter.of.credit.facility');
                    Route::post('financial-institutions/{financialInstitution}/letter-of-credit-facility/create', 'LetterOfCreditFacilityController@store')->name('store.letter.of.credit.facility');
                    Route::get('financial-institutions/{financialInstitution}/letter-of-credit-facility/edit/{letterOfCreditFacility}', 'LetterOfCreditFacilityController@edit')->name('edit.letter.of.credit.facility');
                    Route::put('financial-institutions/{financialInstitution}/letter-of-credit-facility/update/{letterOfCreditFacility}', 'LetterOfCreditFacilityController@update')->name('update.letter.of.credit.facility');
                    Route::delete('financial-institutions/{financialInstitution}/letter-of-credit-facility/delete/{letterOfCreditFacility}', 'LetterOfCreditFacilityController@destroy')->name('delete.letter.of.credit.facility');
                    Route::post('financial-institutions/{financialInstitution}/letter-of-credit-facility/renew/{letterOfCreditFacility}', 'LetterOfCreditFacilityController@renew')->name('letter-of-credit-facility.renew');
                    Route::delete('financial-institutions/{financialInstitution}/letter-of-credit-facility/renew/{letterOfCreditFacility}', 'LetterOfCreditFacilityController@deleteRenewal')->name('letter-of-credit-facility.delete-renewal');

                    
                    
                    
                    
                    Route::get('aging-analysis/{modelType}', 'AgingController@index')
                        ->whereIn('modelType', ['CustomerInvoice', 'SupplierInvoice'])
                        ->name('view.aging.analysis');
                    Route::post('aging-analysis/{modelType}', 'AgingController@result')
                        ->whereIn('modelType', ['CustomerInvoice', 'SupplierInvoice'])
                        ->name('result.aging.analysis');
                    Route::post('aging-analysis/{modelType}/print', 'AgingController@print')
                        ->whereIn('modelType', ['CustomerInvoice', 'SupplierInvoice'])
                        ->name('print.aging.analysis');
                    
                    
                    
                    
                    Route::get('effectiveness-index-report/collection', 'CollectionEffectivenessIndexController@index')->name('view.collections.effectiveness.index');
                    Route::post('effectiveness-index-report/collection', 'CollectionEffectivenessIndexController@result')->name('result.collections.effectiveness.index');
                    Route::post('effectiveness-index-report/collection/print', 'CollectionEffectivenessIndexController@print')->name('print.collections.effectiveness.index');
                    // Supplier-side counterpart — completes what the controller's
                    // own modelType-detection logic (in_array('collection', $request->segments()))
                    // was already written to support; only this route + the
                    // sidebar entry were ever missing. See CollectionEffectivenessIndexController's docblock.
                    Route::get('effectiveness-index-report/payment', 'CollectionEffectivenessIndexController@index')->name('view.payments.effectiveness.index');
                    Route::post('effectiveness-index-report/payment', 'CollectionEffectivenessIndexController@result')->name('result.payments.effectiveness.index');
                    Route::post('effectiveness-index-report/payment/print', 'CollectionEffectivenessIndexController@print')->name('print.payments.effectiveness.index');


                    Route::get('safe-statement', 'SafeStatementController@index')->name('view.safe.statement');
                    Route::get('safe-statement/result', 'SafeStatementController@result')->name('result.safe.statement');
                    Route::get('safe-statement/export', 'SafeStatementController@exportExcel')->name('export.safe.statement');
                    Route::get('safe-statement/print', 'SafeStatementController@print')->name('print.safe.statement');

                    Route::get('cash-expense-statement', 'CashExpenseStatementController@index')->name('view.cash.expense.statement');
                    Route::get('cash-expense-statement/result', 'CashExpenseStatementController@result')->name('result.cash.expense.statement');
                    Route::get('cash-expense-statement/export', 'CashExpenseStatementController@exportExcel')->name('export.cash.expense.statement');
                    Route::get('cash-expense-statement/print', 'CashExpenseStatementController@print')->name('print.cash.expense.statement');
                    
                    Route::get('partners-statement', 'PartnersStatementController@index')->name('view.partners.statement');
                    Route::get('partners-statement/partners-by-type', 'PartnersStatementController@getPartnersByType')->name('partners.statement.partners.by.type');
                    Route::get('partners-statement/result', 'PartnersStatementController@result')->name('result.partners.statement');
                    Route::get('partners-statement/export', 'PartnersStatementController@exportExcel')->name('export.partners.statement');
                    Route::get('partners-statement/print', 'PartnersStatementController@print')->name('print.partners.statement');

                    /**
                     * Feature (client requested, 2026-08-15): Taxes & Insurance
                     * moved out of Partner Statement's Type dropdown into its
                     * own dedicated report — see TaxesInsuranceStatementController
                     * for why.
                     */
                    Route::get('taxes-insurance-statement', 'TaxesInsuranceStatementController@index')->name('view.taxes.insurance.statement');
                    Route::get('taxes-insurance-statement/result', 'TaxesInsuranceStatementController@result')->name('result.taxes.insurance.statement');
                    Route::get('taxes-insurance-statement/print', 'TaxesInsuranceStatementController@print')->name('print.taxes.insurance.statement');
                    
                    
                    Route::get('show-bank-statement', 'BankStatementController@index')->name('view.bank.statement');
                    Route::get('bank-statement', 'BankStatementController@result')->name('result.bank.statement');
                    Route::get('bank-statement/account-numbers', 'BankStatementController@getAccountNumbers')->name('bank.statement.account.numbers');
                    Route::get('bank-statement/export', 'BankStatementController@exportExcel')->name('export.bank.statement');
                    Route::get('bank-statement/print', 'BankStatementController@print')->name('print.bank.statement');

                    Route::get('factoring-statement', 'FactoringStatementController@index')->name('view.factoring.statement');
                    Route::get('factoring-statement/result', 'FactoringStatementController@result')->name('result.factoring.statement');
                    Route::get('factoring-statement/export', 'FactoringStatementController@exportExcel')->name('export.factoring.statement');
                    Route::get('factoring-statement/print', 'FactoringStatementController@print')->name('print.factoring.statement');
                    Route::get('factoring-statement/currencies', 'FactoringStatementController@getCurrencies')->name('factoring.statement.currencies');
                    Route::get('factoring-statement/contracts', 'FactoringStatementController@getContracts')->name('factoring.statement.contracts');

                    // Leasing Contract Statement — the sidebar route to the
                    // same statement the 📄 button on a contract list opens,
                    // reachable without knowing the leasing company first.
                    Route::get('leasing-contract-statement', 'LeasingContractStatementController@index')->name('view.leasing.contract.statement');
                    Route::get('leasing-contract-statement/result', 'LeasingContractStatementController@result')->name('result.leasing.contract.statement');
                    Route::get('leasing-contract-statement/print', 'LeasingContractStatementController@print')->name('print.leasing.contract.statement');
                    Route::get('leasing-contract-statement/currencies', 'LeasingContractStatementController@getCurrencies')->name('leasing.contract.statement.currencies');
                    Route::get('leasing-contract-statement/contracts', 'LeasingContractStatementController@getContracts')->name('leasing.contract.statement.contracts');

                    Route::get('factoring-charges-statement', 'FactoringChargesStatementController@index')->name('view.factoring.charges.statement');
                    Route::get('factoring-charges-statement/result', 'FactoringChargesStatementController@result')->name('result.factoring.charges.statement');
                    Route::get('factoring-charges-statement/export', 'FactoringChargesStatementController@exportExcel')->name('export.factoring.charges.statement');
                    Route::get('factoring-charges-statement/print', 'FactoringChargesStatementController@print')->name('print.factoring.charges.statement');
                    Route::get('factoring-charges-statement/currencies', 'FactoringChargesStatementController@getCurrencies')->name('factoring.charges.statement.currencies');
                    Route::get('factoring-charges-statement/contracts', 'FactoringChargesStatementController@getContracts')->name('factoring.charges.statement.contracts');
                    
                    Route::post('update-commission-fees', 'BankStatementController@updateCommissionFees')->name('update.commission.fees')->middleware('lgOdooUser');
                    Route::post('update-bank-statement-row-fees', 'BankStatementController@updateBankStatementRow')->name('update.bank.statement.debit.or.credit');
                    
                    Route::get('show-lg-by-beneficiary-name-report', 'LgByBeneficiaryNameReportController@index')->name('view.lg.by.beneficiary.name.report');
                    Route::get('lg-by-beneficiary-name-report', 'LgByBeneficiaryNameReportController@result')->name('result.lg.by.beneficiary.name.report');
                    Route::get('lg-by-beneficiary-name-report/export', 'LgByBeneficiaryNameReportController@exportExcel')->name('export.lg.by.beneficiary.name.report');
                    Route::get('lg-by-beneficiary-name-report/print', 'LgByBeneficiaryNameReportController@print')->name('print.lg.by.beneficiary.name.report');
                    
                    Route::get('show-lg-by-bank-name-report', 'LgByBankNameReportController@index')->name('view.lg.by.bank.name.report');
                    Route::get('lg-by-bank-name-report', 'LgByBankNameReportController@result')->name('result.lg.by.bank.name.report');
                    Route::get('lg-by-bank-name-report/export', 'LgByBankNameReportController@exportExcel')->name('export.lg.by.bank.name.report');
                    Route::get('lg-by-bank-name-report/print', 'LgByBankNameReportController@print')->name('print.lg.by.bank.name.report');

                    // Bank Interest, Commissions & Charges Analysis - what each bank cost, by facility.
                    Route::get('bank-charges-analysis-report', 'BankChargesAnalysisReportController@index')->name('view.bank.charges.analysis.report');
                    Route::get('bank-charges-analysis-report/result', 'BankChargesAnalysisReportController@result')->name('result.bank.charges.analysis.report');
                    Route::get('bank-charges-analysis-report/export', 'BankChargesAnalysisReportController@exportExcel')->name('export.bank.charges.analysis.report');
                    Route::get('bank-charges-analysis-report/print', 'BankChargesAnalysisReportController@print')->name('print.bank.charges.analysis.report');

                    // Expired LGs - every LG past its expiry as of today, never cancelled.
                    Route::get('show-expired-lgs-report', 'ExpiredLgsReportController@index')->name('view.expired.lgs.report');
                    Route::get('expired-lgs-report', 'ExpiredLgsReportController@result')->name('result.expired.lgs.report');
                    Route::get('expired-lgs-report/export', 'ExpiredLgsReportController@exportExcel')->name('export.expired.lgs.report');
                    Route::get('expired-lgs-report/print', 'ExpiredLgsReportController@print')->name('print.expired.lgs.report');

                    // Cheques Report - received / payable cheques due on or after a date.
                    Route::get('cheques-report', 'ChequesReportController@index')->name('view.cheques.report');
                    Route::get('cheques-report/result', 'ChequesReportController@result')->name('result.cheques.report');
                    Route::get('cheques-report/export', 'ChequesReportController@exportExcel')->name('export.cheques.report');
                    Route::get('cheques-report/print', 'ChequesReportController@print')->name('print.cheques.report');

                    // Down Payment Report - customer / supplier down payments with settled amount and balance.
                    Route::get('down-payment-report', 'DownPaymentReportController@index')->name('view.down.payment.report');
                    Route::get('down-payment-report/result', 'DownPaymentReportController@result')->name('result.down.payment.report');
                    Route::get('down-payment-report/export', 'DownPaymentReportController@exportExcel')->name('export.down.payment.report');
                    Route::get('down-payment-report/print', 'DownPaymentReportController@print')->name('print.down.payment.report');
                    
                    Route::get('lg-lc-bank-statement', 'LGLCSBanktatementController@index')->name('view.lg.lc.bank.statement');
                    Route::get('lg-lc-bank-statement/result', 'LGLCSBanktatementController@result')->name('result.lg.lc.bank.statement');
                    Route::get('lg-lc-bank-statement/export', 'LGLCSBanktatementController@exportExcel')->name('export.lg.lc.bank.statement');
                    Route::get('lg-lc-bank-statement/print', 'LGLCSBanktatementController@print')->name('print.lg.lc.bank.statement');

                    /**
                     * Cash Cover Statement — the money frozen behind letters
                     * of guarantee and credit, as opposed to the instruments
                     * themselves. Same filter shape as the report above.
                     */
                    Route::get('cash-cover-statement', 'CashCoverStatementController@index')->name('view.cash.cover.statement');
                    Route::get('cash-cover-statement/result', 'CashCoverStatementController@result')->name('result.cash.cover.statement');
                    Route::get('cash-cover-statement/export', 'CashCoverStatementController@exportExcel')->name('export.cash.cover.statement');
                    Route::get('cash-cover-statement/print', 'CashCoverStatementController@print')->name('print.cash.cover.statement');
                    Route::get('get-lg-lc-types', 'LGLCSBanktatementController@getLgOrLcType')->name('get.lc.or.lg.types');

                    /**
                     * ⚠️ Must stay ABOVE customer-balances/{modelType}.
                     *
                     * Laravel matches in registration order, and that
                     * wildcard is a single segment — so registered after
                     * it, this URL was captured as modelType =
                     * 'internal-settlement-invoices' and reached
                     * BalancesController@index, which builds a class name
                     * out of it ('\App\Models\'.$modelType) and died
                     * with a 500. The dialog read that as "no invoices"
                     * and told the user the partner had none.
                     */
                    Route::get('customer-balances/internal-settlement-invoices', 'BalancesController@internalSettlementInvoices')->name('internal.settlement.invoices');

                    /**
                     * modelType is only ever one of these two — it is
                     * turned straight into a model class name. Constrained
                     * so anything else 404s instead of reaching the
                     * controller and blowing up on an unknown class.
                     */
                    Route::get('customer-balances/{modelType}/print', 'BalancesController@print')
                        ->whereIn('modelType', ['CustomerInvoice', 'SupplierInvoice'])
                        ->name('print.balances');
                    Route::get('customer-balances/{modelType}', 'BalancesController@index')
                        ->whereIn('modelType', ['CustomerInvoice', 'SupplierInvoice'])
                        ->name('view.balances');
                    Route::get('/cashvero-dashboard/cash', 'CustomerInvoiceDashboardController@viewCashDashboard')->name('view.customer.invoice.dashboard.cash');
                    Route::get('/cashvero-dashboard/contracts', 'ContractDashboardController@index')->name('view.contracts.dashboard');
                    Route::get('/cashvero-dashboard/contracts/export', 'ContractDashboardController@export')->name('export.contracts.dashboard');

                    Route::get('/cashvero-dashboard/forecast', 'CustomerInvoiceDashboardController@viewForecastDashboard')->name('view.customer.invoice.dashboard.forecast');
                    Route::get('/cashvero-dashboard/lglc', 'CustomerInvoiceDashboardController@viewLGLCDashboard')->name('view.lglc.dashboard');
                    // Route::get('/cashvero-dashboard-update-lg-dashboard','CustomerInvoiceDashboardController@updateLgDashboard')->name('update.lg.table.and.charts');
                    Route::get('/customer-balances/invoices-report/{partnerId}/{currency}/{modelType}', 'CustomerInvoiceDashboardController@showInvoiceReport')->name('view.invoice.report');
                    Route::get('/customer-balances/invoices-report/{partnerId}/{currency}/{modelType}/export', 'CustomerInvoiceDashboardController@exportInvoiceReport')->name('export.invoice.report');
                    Route::get('/customer-balances/invoices-report/{partnerId}/{currency}/{modelType}/print', 'CustomerInvoiceDashboardController@printInvoiceReport')->name('print.invoice.report');
                    Route::get('/customer-balances/invoices-statement-report/{partnerId}/{currency}/{modelType}', 'CustomerInvoiceDashboardController@showInvoiceStatementReport')->name('view.invoice.statement.report');
                    Route::get('/customer-balances/invoices-statement-report/{partnerId}/{currency}/{modelType}/export', 'CustomerInvoiceDashboardController@exportInvoiceStatementReport')->name('export.invoice.statement.report');
                    Route::get('/customer-balances/invoices-statement-report/{partnerId}/{currency}/{modelType}/print', 'CustomerInvoiceDashboardController@printInvoiceStatementReport')
                        ->whereIn('modelType', ['CustomerInvoice', 'SupplierInvoice'])
                        ->name('print.invoice.statement.report');
                    Route::get('/customer-balances/total-net-balance-details/{currency}/{modelType}', 'BalancesController@showTotalNetBalanceDetailsReport')->name('show.total.net.balance.in');
                    /**
                     * Internal settlement — offsets a partner who is
                     * both a customer and a supplier against themselves.
                     * See App\Models\InternalSettlement.
                     */
                    Route::post('/customer-balances/internal-settlement', 'BalancesController@storeInternalSettlement')->name('store.internal.settlement');
                    Route::put('/customer-balances/internal-settlement/{internalSettlement}', 'BalancesController@updateInternalSettlement')->name('update.internal.settlement');
                    Route::delete('/customer-balances/internal-settlement/{internalSettlement}', 'BalancesController@destroyInternalSettlement')->name('delete.internal.settlement');
                    // Route::get('collection-effectiveness-index-report',[]);
                    Route::get('get-contract-name-for-customer-or-supplier', 'getProjectsForCustomerOrSupplierController@handle')->name('get.projects.for.customer.or.supplier');
                    Route::get('get-po-or-so-for-contract', 'getPoOrSoFromContractController@handle')->name('get.po.or.so.from.contract');
                    Route::get('cashflow-report', 'CashFlowReportController@index')->name('view.cashflow.report');
                    Route::get('cashflow-report-result/{returnResultAsArray?}/{cashflowReport?}', 'CashFlowReportController@result')->name('result.cashflow.report');
                    // POST (not GET): receives the client-computed table payload built by
                    // Result.vue's exportExcel() — see CashFlowReportController::exportExcel()'s
                    // own docblock for why this report's export can't be a simple GET.
                    Route::post('cashflow-report-export', 'CashFlowReportController@exportExcel')->name('export.cashflow.report');
                    // POST for the same reason: prints the table the page already computed.
                    Route::post('cashflow-report-print', 'CashFlowReportController@print')->name('print.cashflow.report');
					
					Route::prefix('reports/consolidated-cash-flow')
                ->name('reports.consolidated-cash-flow.')
                ->group(function () {
                    Route::get('/', [\App\Http\Controllers\Reports\ConsolidatedCashFlowReportController::class, 'index'])->name('index');
                    Route::get('/result', [\App\Http\Controllers\Reports\ConsolidatedCashFlowReportController::class, 'result'])->name('result');
                    Route::get('/export', [\App\Http\Controllers\Reports\ConsolidatedCashFlowReportController::class, 'exportExcel'])->name('export');
                    Route::get('/print', [\App\Http\Controllers\Reports\ConsolidatedCashFlowReportController::class, 'print'])->name('print');
                });
				
                    Route::delete('delete-cashflow-report/{cashflowReport}', 'CashFlowReportController@destroy')->name('delete.cashflow.report');
                    Route::get('contract-cashflow-report', 'ContractCashFlowReportController@index')->name('view.contract.cashflow.report');
					Route::get('contract-cashflow-report-result/{returnResultAsArray?}/{cashflowReport?}', 'ContractCashFlowReportController@result')->name('result.contract.cashflow.report');
                    

                    Route::get('withdrawals-settlements-report', 'WithdrawalsSettlementReportController@index')->name('view.withdrawals.settlement.report');
                    Route::post('withdrawals-settlements-report', 'WithdrawalsSettlementReportController@result')->name('result.withdrawals.settlement.report');
                    Route::get('withdrawals-settlements-report/export', 'WithdrawalsSettlementReportController@exportExcel')->name('export.withdrawals.settlement.report');
                    Route::get('withdrawals-settlements-report/print', 'WithdrawalsSettlementReportController@print')->name('print.withdrawals.settlement.report');
                    Route::get('withdrawals-settlements-report/banks', 'WithdrawalsSettlementReportController@banksByAccountType')->name('withdrawals.settlement.banks');

                    Route::get('refresh-withdrawal-dues-report', 'WithdrawalsSettlementReportController@refreshReport')->name('refresh.withdrawal.report'); // ajax

                    
                    Route::get('down-payment-contracts/{partnerId}/{modelType}/{currency}', 'DownPaymentContractsController@viewContractsWithDownPayments')->name('view.contracts.down.payments');
                    Route::get('down-payment-contracts-settlements/{downPaymentId}/{modelType}', 'DownPaymentContractsController@downPaymentSettlements')->name('view.down.payment.settlement');
                    Route::post('store-down-payment-settlement/{downPaymentId}/{partnerId}/{modelType}', 'DownPaymentContractsController@storeDownPaymentSettlement')->name('store.down.payment.settlement');
                    
                    Route::post('read-odoo-invoices', 'ReadOdooInvoices@handle')->name('read-odoo-invoices');
                    Route::post('read-odoo-contracts', 'ReadOdooContracts@handle')->name('read-odoo-contracts');
                    Route::post('read-odoo-partners', 'ReadOdooPartners@handle')->name('read-odoo-partners');
                    Route::post('send-odoo-collection-or-payments', 'SendOdooCollectionOrPayment@handle')->name('send-odoo-collection-or-payments');
                    /**
                     * Written guides — text only, no company data, so
                     * every signed-in user may read one. The {page} key
                     * is validated against the registry in the
                     * controller, which 404s anything unknown.
                     */
                    Route::get('instructions/{page}', 'InstructionsController@show')->name('view.instructions');

                    Route::get('money-received', 'MoneyReceivedController@index')->name('view.money.receive');
                    Route::post('resend-odoo-money/{moneyReceived}', 'MoneyReceivedController@resendToOdoo')->name('resend.with.odoo');
                    /**
                     * * تفاصيل الفواتير المسوّاة — بوب اب للقراءة فقط في صفحة الـ index
                     */
                    Route::get('money-received-settlements-info/{moneyReceived}', 'MoneyReceivedController@settlementsInfo')->name('money.received.settlements.info');
                    Route::get('money-payment-settlements-info/{moneyPayment}', 'MoneyPaymentController@settlementsInfo')->name('money.payment.settlements.info');
                    Route::get('money-received/create/{model?}', 'MoneyReceivedController@create')->name('create.money.receive');
                    Route::get('money-received/print/{moneyReceived}', 'MoneyReceivedController@print')->name('print.money.receive');
                    Route::post('money-received/create', 'MoneyReceivedController@store')->name('store.money.receive');
                    Route::get('money-received/edit/{moneyReceived}', 'MoneyReceivedController@edit')->name('edit.money.receive');
                    Route::put('money-received/update/{moneyReceived}', 'MoneyReceivedController@update')->name('update.money.receive');
                    Route::delete('money-received/delete/{moneyReceived}', 'MoneyReceivedController@destroy')->name('delete.money.receive');
                    Route::get('money-received/get-invoice-numbers/{customer_name}/{currency?}', 'MoneyReceivedController@getInvoiceNumber')->name('lookup.money.received.invoice.numbers'); // ajax request
                    Route::get('money-received/get-account-numbers-based-on-account-type/{accountType}/{currency}/{financialInstitutionId}', 'MoneyReceivedController@getAccountNumbersForAccountType')->name('lookup.money.received.account.numbers'); // ajax request
                    Route::get('money-received/get-account-ids-based-on-account-type/{accountType}/{currency}/{financialInstitutionId}', 'MoneyReceivedController@getAccountIdsForAccountType')->name('lookup.money.received.account.ids'); // ajax request
                    Route::get('money-received/get-net-balance-based-on-account-number', 'MoneyReceivedController@updateNetBalanceBasedOnAccountNumber')->name('update.balance.and.net.balance.based.on.account.number');
                    Route::get('money-received/get-net-balance-based-on-account-id-by-ajax/{accountType}/{accountId}/{financialInstitutionId}', 'MoneyReceivedController@updateNetBalanceBasedOnAccountIdByAjax')->name('update.balance.and.net.balance.based.on.account.id.ajax');
                    Route::get('money-received/get-account-amount-based-on-account-id/{accountType}/{accountId}/{financialInstitutionId}', 'MoneyReceivedController@getAccountAmountForAccountId')->name('get.account.amount.based.on.account.id'); // ajax request
                    Route::get('get-customers-based-on-currency/{currencyName}', 'MoneyReceivedController@getCustomersBasedOnCurrency')->name('lookup.customers.by.currency');
                    Route::get('get-partners-based-on-type/{currencyName}', 'MoneyReceivedController@getPartnersBasedOnCurrency');
                    Route::get('get-beneficiary-name-from-lg-issuance-based-on-currency', 'LetterOfGuaranteeIssuanceController@getBeneficiaryNameByCurrency')->name('get.beneficiary.name.by.currency');
                    Route::get('get-bank-name-from-lg-issuance-based-on-currency', 'LetterOfGuaranteeIssuanceController@getBankNameByCurrency')->name('get.bank.name.by.currency');
                    
                    Route::get('get-interest-rate-for-financial-institution-id', 'FinancialInstitutionController@getInterestRateForFinancialInstitution')->name('get.interest.rate.for.financial.institution.id');

                    // money payments
                    
                    Route::get('money-payment', 'MoneyPaymentController@index')->name('view.money.payment');

                    Route::get('factoring/without-recourse', 'FactoringWithoutRecourseController@index')->name('factoring.without-recourse.index');
                    Route::get('factoring/without-recourse/create', 'FactoringWithoutRecourseController@create')->name('factoring.without-recourse.create');
                    Route::post('factoring/without-recourse/store', 'FactoringWithoutRecourseController@store')->name('factoring.without-recourse.store');
                    Route::get('factoring/without-recourse/{factoringTransaction}/edit', 'FactoringWithoutRecourseController@edit')->name('factoring.without-recourse.edit');
                    Route::put('factoring/without-recourse/{factoringTransaction}/update', 'FactoringWithoutRecourseController@update')->name('factoring.without-recourse.update');
                    Route::post('factoring/without-recourse/{factoringTransaction}/mark-as-settled', 'FactoringWithoutRecourseController@markAsSettled')->name('factoring.without-recourse.mark-as-settled');
                    Route::post('factoring/without-recourse/{factoringTransaction}/revert-settlement', 'FactoringWithoutRecourseController@revertSettlement')->name('factoring.without-recourse.revert-settlement');
                    Route::post('factoring/without-recourse/{factoringTransaction}/mark-difference-received', 'FactoringWithoutRecourseController@markDifferenceReceived')->name('factoring.without-recourse.mark-difference-received');
                    Route::post('factoring/without-recourse/{factoringTransaction}/revert-difference-received', 'FactoringWithoutRecourseController@revertDifferenceReceived')->name('factoring.without-recourse.revert-difference-received');
                    Route::delete('factoring/without-recourse/{factoringTransaction}', 'FactoringWithoutRecourseController@destroy')->name('factoring.without-recourse.destroy');
                    Route::get('factoring/without-recourse/contracts/{factoringCompany}', 'FactoringWithoutRecourseController@getContracts')->name('lookup.factoring.without.recourse.contracts');
                    Route::get('factoring/without-recourse/currencies/{customerId}', 'FactoringWithoutRecourseController@getInvoiceCurrencies')->name('lookup.factoring.without.recourse.currencies');
                    Route::get('factoring/without-recourse/invoices/{customerId}/{currency?}', 'FactoringWithoutRecourseController@getInvoices')->name('lookup.factoring.without.recourse.invoices');
                    Route::post('factoring/without-recourse/calculate', 'FactoringWithoutRecourseController@calculate')->name('factoring.without-recourse.calculate');
                    Route::get('factoring/with-recourse', 'FactoringWithRecourseController@index')->name('factoring.with-recourse.index');
                    Route::get('factoring/with-recourse/create', 'FactoringWithRecourseController@create')->name('factoring.with-recourse.create');
                    Route::post('factoring/with-recourse/store', 'FactoringWithRecourseController@store')->name('factoring.with-recourse.store');
                    Route::get('factoring/with-recourse/{factoringTransaction}/edit', 'FactoringWithRecourseController@edit')->name('factoring.with-recourse.edit');
                    Route::put('factoring/with-recourse/{factoringTransaction}/update', 'FactoringWithRecourseController@update')->name('factoring.with-recourse.update');
                    Route::post('factoring/with-recourse/{factoringTransaction}/mark-collected', 'FactoringWithRecourseController@markCollected')->name('factoring.with-recourse.mark-collected');
                    Route::post('factoring/with-recourse/{factoringTransaction}/revert-collected', 'FactoringWithRecourseController@revertCollected')->name('factoring.with-recourse.revert-collected');
                    Route::post('factoring/with-recourse/{factoringTransaction}/mark-rejected', 'FactoringWithRecourseController@markRejected')->name('factoring.with-recourse.mark-rejected');
                    Route::post('factoring/with-recourse/{factoringTransaction}/revert-rejected', 'FactoringWithRecourseController@revertRejected')->name('factoring.with-recourse.revert-rejected');
                    Route::delete('factoring/with-recourse/{factoringTransaction}', 'FactoringWithRecourseController@destroy')->name('factoring.with-recourse.destroy');
                    Route::get('factoring/with-recourse/contracts/{factoringCompany}', 'FactoringWithRecourseController@getContracts')->name('lookup.factoring.with.recourse.contracts');
                    Route::get('factoring/with-recourse/currencies/{customerId}', 'FactoringWithRecourseController@getInvoiceCurrencies')->name('lookup.factoring.with.recourse.currencies');
                    Route::get('factoring/with-recourse/invoices/{customerId}/{currency?}', 'FactoringWithRecourseController@getInvoices')->name('lookup.factoring.with.recourse.invoices');
                    Route::post('factoring/with-recourse/calculate', 'FactoringWithRecourseController@calculate')->name('factoring.with-recourse.calculate');
                    Route::get('money-payment/create/{model?}', 'MoneyPaymentController@create')->name('create.money.payment');
                    Route::get('money-payment/print/{moneyPayment}', 'MoneyPaymentController@print')->name('print.money.payment');
                    Route::post('money-payment/create', 'MoneyPaymentController@store')->name('store.money.payment');
                    Route::get('money-payment/edit/{moneyPayment}', 'MoneyPaymentController@edit')->name('edit.money.payment');
                    Route::put('money-payment/update/{moneyPayment}', 'MoneyPaymentController@update')->name('update.money.payment');
                    Route::delete('money-payment/delete/{moneyPayment}', 'MoneyPaymentController@destroy')->name('delete.money.payment');
                    Route::get('money-payment/get-invoice-numbers/{supplier_name}/{currency?}', 'MoneyPaymentController@getInvoiceNumber')->name('lookup.money.payment.invoice.numbers'); // ajax request
                    Route::get('money-payment/get-account-numbers-based-on-account-type/{accountType}/{currency}/{financialInstitutionId}', 'MoneyPaymentController@getAccountNumbersForAccountType')->name('lookup.money.payment.account.numbers'); // ajax request
                    Route::post('mark-payable-cheques-as-paid', 'MoneyPaymentController@markChequesAsPaid')->name('payable.cheque.mark.as.paid');
                    Route::post('unmark-payable-cheques-as-paid', 'MoneyPaymentController@unmarkChequesAsPaid')->name('payable.cheque.unmark.as.paid');
                    Route::get('get-supplier-invoices', 'SupplierInvoicesController@getSupplierInvoicesForSupplier')->name('get.supplier.invoices');
                    Route::get('get-suppliers-based-on-currency/{currencyName}', 'MoneyPaymentController@getSuppliersBasedOnCurrency')->name('lookup.suppliers.by.currency');
                    Route::get('get-partners-based-on-type/{currencyName}', 'MoneyPaymentController@getPartnersBasedOnCurrency')->name('lookup.partners.by.type.money.payment');
                    Route::get('get-current-end-balance-of-current-account', 'MoneyPaymentController@getCashInSafeStatementEndBalance')->name('get.current.end.balance.of.cash.in.safe.statement');
                    // cash expense
                    Route::get('get-exchange-rate-for-date-and-currencies', 'ForeignExchangeRateController@getExchangeRate')->name('get.exchange.rate.for.date.and.currencies');
                    
                    Route::get('cash-expense', 'CashExpenseController@index')->name('view.cash.expense');
                    Route::get('cash-expense/create/{model?}', 'CashExpenseController@create')->name('create.cash.expense');
                    Route::get('cash-expense/print/{cashExpense}', 'CashExpenseController@print')->name('print.cash.expense');
                    Route::post('cash-expense/create', 'CashExpenseController@store')->name('store.cash.expense');
                    Route::get('cash-expense/edit/{cashExpense}', 'CashExpenseController@edit')->name('edit.cash.expense');
                    /**
                     * "Copy" — opens the CREATE form pre-filled from an
                     * existing expense, ready to save as a new one. It
                     * writes nothing itself, so it is gated by
                     * cash_expense.create (what it leads to), not by
                     * .view or .update.
                     */
                    Route::get('cash-expense/copy/{cashExpense}', 'CashExpenseController@copy')->name('copy.cash.expense');
                   
                    Route::put('cash-expense/update/{cashExpense}', 'CashExpenseController@update')->name('update.cash.expense');
                    Route::delete('cash-expense/delete/{cashExpense}', 'CashExpenseController@destroy')->name('delete.cash.expense');
                    Route::get('cash-expense/get-account-numbers-based-on-account-type/{accountType}/{currency}/{financialInstitutionId}', 'CashExpenseController@getAccountNumbersForAccountType')->name('lookup.cash.expense.account.numbers'); // ajax request
                    Route::post('cash-expense-mark-payable-cheques-as-paid', 'CashExpenseController@markChequesAsPaid')->name('cash.expense.payable.cheque.mark.as.paid');
                    Route::post('cash-expense-unmark-payable-cheques-as-paid', 'CashExpenseController@unmarkChequesAsPaid')->name('cash.expense.payable.cheque.unmark.as.paid');
                    Route::post('cash-expense-mark-outgoing-transfer-as-paid', 'CashExpenseController@markOutgoingTransfersAsPaid')->name('cash.expense.outgoing.transfer.mark.as.paid');

                    
                    Route::post('adjust-customer-due-invoices', 'CashFlowReportController@adjustCustomerDueInvoices')->name('adjust.customer.dues.invoices');
                    Route::post('adjust-loan-past-due-installments', 'CashFlowReportController@adjustLoanPastDueInstallments')->name('adjust.loan.past.dues.installments');
                    Route::post('save-projections', 'CashFlowReportController@saveProjection')->name('save.projection');
                    // Route::post('adjust-loan-past-due-installments','CashFlowReportController@storeProjection')->name('store.projection');
                    
                    // Route::get('unapplied-amounts/{partnerId}/{modelType}', 'UnappliedAmountController@index')->name('view.settlement.by.unapplied.amounts');
                    // Route::get('unapplied-amounts/create/{customerInvoiceId}/{modelType}', 'UnappliedAmountController@create')->name('create.settlement.by.unapplied.amounts');
                    // Route::post('unapplied-amounts/create/{modelType}', 'UnappliedAmountController@store')->name('store.settlement.by.unapplied.amounts');
                    // Route::put('unapplied-amounts/update/{modelType}/{unappliedAmountId}/{settlementId}', 'UnappliedAmountController@update')->name('update.settlement.by.unapplied.amounts');
                    // Route::get('unapplied-amounts/edit/{invoice_number}/{settlementId}/{modelType}', 'UnappliedAmountController@edit')->name('edit.settlement.by.unapplied.amounts');
                });

             
      

                Route::post('send-cheques-to-collection', 'MoneyReceivedController@sendToCollection')->name('cheque.send.to.collection');
                Route::get('send-cheques-to-safe/{moneyReceived}', 'MoneyReceivedController@sendToSafe')->name('cheque.send.to.safe');
                Route::post('send-cheques-to-collection/{moneyReceived}', 'MoneyReceivedController@applyCollection')->name('cheque.apply.collection');
                Route::get('send-cheques-to-rejected-safe/{moneyReceived}', 'MoneyReceivedController@sendToSafeAsRejected')->name('cheque.send.to.rejected.safe');
                Route::get('send-cheques-to-under-collection-safe/{moneyReceived}', 'MoneyReceivedController@sendToUnderCollection')->name('cheque.send.to.under.collection');
                Route::get('down-payments/get-contracts-for-customer-with-start-and-end-date', 'MoneyReceivedController@getContractsForCustomerWithStartAndEndDate')->name('get.contracts.for.customer.with.start.and.end.date'); // ajax request
                Route::get('down-payments/get-contracts-for-customer', 'MoneyReceivedController@getContractsForCustomer')->name('get.contracts.for.customer'); // ajax request
                Route::get('down-payments/get-contracts-for-supplier', 'MoneyPaymentController@getContractsForSupplier')->name('get.contracts.for.supplier'); // ajax request
                // The "Through Leasing" card's second dropdown — contracts of the
                // chosen leasing company, with the room available on the payment date.
                Route::get('money-payment/get-leasing-contracts', 'MoneyPaymentController@getLeasingContractsForCompany')->name('get.leasing.contracts.for.company'); // ajax request
                Route::get('down-payments/get-sales-orders-for-contract/{contract_id}/{currency?}', 'MoneyReceivedController@getSalesOrdersForContract')->name('lookup.down.payments.sales.orders'); // ajax request
                Route::get('down-payments/get-purchases-orders-for-contract/{contract_id}/{currency?}', 'MoneyPaymentController@getSalesOrdersForContract')->name('lookup.down.payments.purchase.orders'); // ajax request
                Route::post('update-payable-cheques/{moneyPayment}/{payableCheque}', 'MoneyPaymentController@updateOpeningPayableCheque')->name('update.opening.payable.cheque');
                Route::get('/create-item/{model}', 'SalesGatheringTestController@createModel')->name('create.sales.form');
                Route::post('/create-item/{model}', 'SalesGatheringTestController@storeModel')->name('admin.store.analysis');

                Route::get('/create-item/{model}/edit/{modelId}', 'SalesGatheringTestController@editModel')->name('edit.sales.form');
                Route::post('/create-item/{model}/update/{modelId}', 'SalesGatheringTestController@updateModel')->name('admin.update.analysis');


               


                //########### Exportable Fields Selection Routes ############
                Route::get('fieldsToBeExported/{model}/{view}', 'ExportTable@customizedTableField')->name('table.fields.selection.view');
                Route::post('fieldsToBeExportedSave/{model}/{modelName}', 'ExportTable@customizedTableFieldSave')->name('table.fields.selection.save');
            });
        });
});

Route::delete('deleteMultiRowsFromCaching/{company}/{modelName}', [DeleteMultiRowsFromCaching::class, '__invoke'])->middleware('auth')->name('deleteMultiRowsFromCaching');
Route::delete('deleteAllRowsFromCaching/{company}/{modelType}', [DeleteAllRowsFromCaching::class, '__invoke'])->middleware('auth')->name('deleteAllCaches');
Route::post('get-uploading-percentage/{companyId}/{modelName}', [getUploadPercentage::class, '__invoke'])->middleware('auth')->name('upload.percentage');
Route::delete('{lang}/remove-company-image/{company}', function ($lang, Company $company) {
    // Security (SEC-12): only the company's own users (or a Super Admin) may remove its logo, and the
    // request is a DELETE so a plain link in an e-mail or on another website cannot trigger it.
    $user = auth()->user();
    abort_unless($user->isSuperAdmin() || $user->companies->contains('id', $company->id), 403);

    if ($company->getFirstMedia('default')) {
        $company->getFirstMedia('default')->delete();
    }

    return redirect()->back()->with('success', __('Company Image Has Been Deleted Successfully'));
})->middleware('auth')->name('remove.company.image');

Route::get('removeSessionForRedirect', function () {
    if (session()->has('redirectTo')) {
        $url = session()->get('redirectTo');
        session()->forget('redirectTo');

        return response()->json([
            'status' => true,
            'url' => $url
        ]);
    }
})->middleware('auth')->name('remove.session.for.redirect');



// Route::get('salah', );

Route::group(
    [
        'prefix' => LaravelLocalization::setLocale(),
        'middleware' => ['localeSessionRedirect', 'localizationRedirect', 'localeViewPath', 'auth', 'checkIfAccountExpired', 'can:view cash flow report'],
    ],
    function () {
        Route::prefix('{company}')->group(function () {
            
        });
    }
);
