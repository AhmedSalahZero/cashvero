<?php

/**
 * What the SQUAD Demo build deliberately does NOT send, each with its reason.
 *
 * DemoCompanyRouteCoverageTest takes every route of a company that writes data and requires it
 * to be either sent by a demo step (DemoStep::covers()) or listed here. A new form added to the
 * app fails that test until it is given demo data or a reason here.
 */
return [
    /*
     * Whole kinds of routes, matched on the route name. The first pattern that matches wins.
     */
    'patterns' => [
        '/^(update\.|.*\.update$|.*-edit-rates$|.*\.edit\.|lending\.information\.edit)/' => 'Edits an existing record. The demo builds the records; their edit screens open filled (DemoCompanyPagesTest).',
        '/(revert|reverse|unmark|\.reset$|back\.to\.running)/' => 'Undoes an action. The demo shows the state after the action, which is what a client sees.',
        '/(odoo|resend\.with\.odoo)/i' => 'Odoo integration: the demo company has no Odoo server.',
        '/^(salesGathering|salesGatheringTest|salesGatheringImport|last\.upload\.failed|import\.)/' => 'Excel upload. Its rows land in the same tables the demo fills through the forms; the upload itself is shown live.',
        '/^result\./' => 'A report query: nothing is saved. Opened with data by DemoCompanyPagesTest.',
        '/\.calculate$/' => 'Live calculation for the form, nothing is saved.',
        '/^print\./' => 'Prints a report the user already has on screen (PDF); nothing is saved.',
    ],

    /*
     * Single routes.
     */
    'routes' => [
        'lock.or.unlock.bank.account' => 'Locks an account; a locked account refuses new movements, which would only hide data in a demo.',
        'lock.or.unlock.financial.institutions.account' => 'Same as lock.or.unlock.bank.account.',
        'apply.against.lending' => 'OverdraftAgainstAssignmentOfContractController::applyAgainstLending is empty: it saves nothing.',
        'mark.notifications.as.read' => 'Marks every notification read; the demo keeps them unread so the counters show.',
        'contract.mark.as.running' => 'Only moves a finished contract back to running (an undo). The demo has finished and running contracts.',
        'add.new.partner.type' => 'AddNewCustomerController::addNew2 is the same code as add.new.partner (sent by the settings step); the {type} in the address is not read, and no page calls this route.',
        'admin.update.analysis' => 'Super admin screen that edits a row of an uploaded Excel analysis (SalesGatheringTest); the demo has no uploads.',
        'export.cashflow.report' => 'Downloads the cash flow report as Excel; it saves nothing.',
        'lc-settlement-internal-money-transfers.store' => 'The older standalone form for the same LC settlement transfer that the Settle popup records (lc-settlement-internal-money-transfers.settle, sent by the LC step).',
    ],

    /*
     * Routes the patterns above would exclude, but that are the only way to add some data
     * (deductions on an invoice, LG commission confirmation, bank fees).
     * update.opening.payable.cheque is not here: no screen calls it (only RoutePermissionMap names it).
     * A demo step must send them.
     */
    'must_cover' => [
        'update.invoice.deductions',
        'update.commission.fees',
        'update.bank.statement.debit.or.credit',
    ],

    /*
     * GET routes DemoCompanyPagesTest does not open on their own, matched on the route name: they
     * are not screens but answers to a screen, and only make sense with the input that screen sends.
     */
    'pages_not_opened' => [
        '/^(result|print|export)\./' => 'Report output: the report form sends the account, dates and filters it needs. The report forms themselves are opened.',
        '/^refresh\./' => 'Reloads a chart or report on a page with the dates the page sends.',
        '/^(get\.|lookup\.|generate\.|update\..*\.based\.on\.|.*\.statement\.(contracts|currencies)$)/' => 'Ajax lookup a form calls with the record chosen in it (a customer, a bank, a contract).',
        '/^reports\.consolidated-cash-flow\.(result|export|print)$/' => 'Report output (same as result.* and print.*): the consolidated cash flow form sends the start and end dates.',
        '/^withdrawals\.settlement\.banks$/' => 'Ajax lookup the withdrawals settlement report calls with the account type chosen in it.',
        '/^salesGathering\.index$/' => 'Resource route with no upload type: it falls back to "SalesGathering", which getUploadParamsFromType does not know, so it fails for every company. Nothing in the app links to it; the upload screens are reached with a type.',
    ],

    /*
     * Pages that only send the user on to another page, with no message. DemoCompanyPagesTest
     * takes their redirect as opened; any other redirect is a refusal.
     */
    'pages_that_redirect' => [
        'home.redirect' => 'HomeController::redirectFun refreshes the current account statements and the due invoices (ReactiveCurrentAccountStatement, CheckDueAndPastedInvoicesJob), then sends the user to the cash dashboard. It writes on GET, as it does for anyone who opens the company, and is opened on purpose to check those jobs run on the demo data.',
        'view.notifications' => 'NotificationsController::index: the notifications page was removed, the top bar bell reads notifications.detail.',
        'edit.foreign.exchange.rate' => 'ForeignExchangeRateController::edit opens the edit form inside the exchange rates page (view.foreign.exchange.rate?edit=id).',
    ],

    /*
     * Pages DemoCompanyPagesTest would take for a list by their name (view.*, *.index) that are
     * forms: their props hold only the options of the form (checked from the props of each page).
     */
    'form_pages' => [
        'notifications-settings.index' => 'NotificationSettings/Form: the notification days settings.',
        'view.cheques.report' => 'Statements/ChequesReport/Index: report filters; the rows come from result.',
        'view.down.payment.report' => 'Statements/DownPaymentReport/Index: report filters.',
        'view.lg.by.bank.name.report' => 'Statements/LgByBankName/Index: report filters.',
        'view.lg.by.beneficiary.name.report' => 'Statements/LgByBeneficiaryName/Index: report filters.',
        'view.partners.statement' => 'Statements/PartnersStatement/Index: report filters.',
        'view.safe.statement' => 'Statements/SafeStatement/Index: report filters.',
        'view.withdrawals.settlement.report' => 'Statements/WithdrawalStatement/Index: report filters.',
        'view.collections.effectiveness.index' => 'CollectionEffectiveness/Form: report filters.',
        'view.payments.effectiveness.index' => 'CollectionEffectiveness/Form: report filters.',
        'view.bank.statement' => 'Statements/BankStatement/Index: report filters.',
        'view.bank.charges.analysis.report' => 'Statements/BankChargesAnalysis/Index: report filters.',
        'view.cash.cover.statement' => 'Statements/CashCoverStatement/Index: report filters.',
        'view.cash.expense.statement' => 'Statements/CashExpenseStatement/Index: report filters.',
        'view.expired.lgs.report' => 'Statements/ExpiredLgs/Index: report filters.',
        'view.factoring.statement' => 'Statements/FactoringStatement/Index: report filters.',
        'view.factoring.charges.statement' => 'Statements/FactoringChargesStatement/Index: report filters.',
        'view.leasing.contract.statement' => 'Statements/LeasingContractStatement/Index: report filters.',
        'view.lg.lc.bank.statement' => 'Statements/LgLcStatement/Index: report filters.',
        'view.taxes.insurance.statement' => 'Statements/TaxesInsurance/Index: report filters.',
        'reports.consolidated-cash-flow.index' => 'ConsolidatedCashFlowReport/Index: the contracts to choose from; the report comes from result.',
        'view.contract.cashflow.report' => 'ContractCashFlowReport/Index: the customers to choose from.',
        'odoo-settings.index' => 'OdooSettings/Form: the Odoo connection settings.',
    ],

    /*
     * Props a list page carries for its filters or forms, not as its own rows. They grow with the
     * company's data, so a page whose own list is empty would still count as having rows.
     */
    'option_props' => [
        'financialInstitutionBanks' => 'The banks to choose from (money received, money paid, factoring).',
    ],

    /*
     * Routes answered on GET that change data. The coverage test treats them like POST routes,
     * and the page test never opens them.
     */
    'get_writers' => [
        'cheque.send.to.under.collection',
        'cheque.send.to.safe',
        'cheque.send.to.rejected.safe',
        'apply.against.lending',
        'mark.notifications.as.read',
    ],

    /*
     * Tables with a company_id that the demo leaves empty, with the reason.
     */
    'tables' => [
        'logs' => 'Page-visit log: filled when someone opens the demo.',
        'caching_company' => 'Progress of an Excel upload.',
        'odoo_settings' => 'Odoo integration: none for the demo.',
        'active_jobs' => 'Background job tracker.',
        'last_upload_file_names' => 'Name of the last uploaded Excel file.',
        'lg_issuance_import_runs' => 'LG Excel import runs.',
        'conversations' => 'Messaging between users: the demo has one user only.',
        'odoo_expenses' => 'Written by the Odoo integration only: no Odoo for the demo.',
        'interest_revenue_accounts' => 'Odoo account codes, saved from the Odoo settings screen: no Odoo for the demo.',
        'temp_deleted_statements' => 'Scratch rows while a statement row is deleted, removed right after (CashInSafeStatement.php:244-248).',
        'tables_fields' => 'Field definitions shared by all companies: company_id is empty in every row.',
    ],
];
