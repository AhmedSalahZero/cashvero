<?php

namespace Tests\Feature\DemoCompany;

use App\Services\DemoCompany\DemoCompanyBuilder;
use App\Services\DemoCompany\DemoScale;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * After the small demo build, Mahmoud opens every page of the demo company: every GET route
 * under /{locale}/{company}. A page whose only parameter is the company is opened as it is; a
 * page for one record (edit, show, print, a statement of one account) is opened for the demo
 * company's first record of the model its controller asks for. Every page must answer without
 * a server error, and every list page must show at least one row.
 *
 * Routes that change data on GET (get_writers in the exclusions file) are never opened. Pages
 * whose extra parameter is not a record (a type, a currency, a date) cannot be guessed and are
 * counted as not opened; the count is printed so it stays visible.
 */
class DemoCompanyPagesTest extends DemoCompanyTestCase
{
    public function test_every_page_of_the_demo_company_opens(): void
    {
        $owner = $this->makeOwner();
        $result = app(DemoCompanyBuilder::class)->build(DemoScale::small());
        $companyId = $result->companyId;
        $exclusions = require base_path('tests/Fixtures/demo_company_exclusions.php');
        // The same list pages for a company with no data: a demo list page has rows when one of its
        // own props lists more than the empty one. The shared props (menus, notifications) and the
        // option lists named in option_props are left out.
        $empty = $this->makeCompany();
        $owner->companies()->attach($empty->id);
        $owner->unsetRelation('companies');

        $failed = [];
        $emptyLists = [];
        $opened = 0;
        $skipped = [];

        foreach ($this->companyPages($exclusions['get_writers'], array_keys($exclusions['pages_not_opened'])) as $name => $route) {
            $candidates = $this->parametersFor($route, $companyId);
            if ($candidates === []) {
                $skipped[] = $name;

                continue;
            }

            // A page for one record is tried on up to five records: the first record of a model can
            // belong to another screen (a with-recourse transaction on the without-recourse edit).
            $problem = null;
            foreach ($candidates as $parameters) {
                $this->app->forgetInstance('currentCompany');
                $response = $this->actingAs($owner)->get(route($name, $parameters));
                $problem = $this->refusal($name, $response, isset($exclusions['pages_that_redirect'][$name]));
                if ($problem === null) {
                    break;
                }
            }
            $opened++;

            if ($problem) {
                $failed[] = $problem;

                continue;
            }
            if ($this->isListPage($name) && ! isset($exclusions['form_pages'][$name]) && count($candidates[0]) === 1) {
                $demoRows = $this->listedItems($response, array_keys($exclusions['option_props']));
                $this->app->forgetInstance('currentCompany');
                $emptyRows = $this->listedItems($this->actingAs($owner)->get(route($name, ['company' => $empty->id])), array_keys($exclusions['option_props']));
                if ($demoRows !== null && ! $this->listsMore($demoRows, $emptyRows ?? [])) {
                    $emptyLists[] = "{$name} (".json_encode($demoRows).', the empty company has '.json_encode($emptyRows).')';
                }
            }
        }

        fwrite(STDERR, sprintf("\n[pages] %d opened, %d not opened (a parameter that is not a record): %s\n", $opened, count($skipped), implode(', ', $skipped)));

        $this->assertSame([], $failed, 'Pages of the demo company that do not open.');
        $this->assertSame([], $emptyLists, 'List pages of the demo company that show no row.');
    }

    /**
     * Mahmoud opens any bank of the demo and then any of its facility pages (from the bank's menu
     * on the financial institutions page): the list he lands on shows at least one facility. The
     * deposit pages open on their Running tab, and the loans page lists only loans still running.
     */
    public function test_every_bank_has_every_facility(): void
    {
        $owner = $this->makeOwner();
        $companyId = app(DemoCompanyBuilder::class)->build(DemoScale::small())->companyId;

        // page => the prop holding the list shown when the page opens
        $pages = [
            'view.clean.overdraft' => 'rows', 'view.fully.secured.overdraft' => 'rows', 'view.overdraft.against.commercial.paper' => 'rows',
            'view.overdraft.against.assignment.of.contract' => 'rows', 'view.letter.of.guarantee.facility' => 'rows', 'view.letter.of.credit.facility' => 'rows',
            'loans.index' => 'rows', 'view.time.of.deposit' => 'deposits.running', 'view.certificates.of.deposit' => 'deposits.running',
        ];
        $banks = DB::table('financial_institutions')->where('company_id', $companyId)->where('type', 'bank')->pluck('branch_name', 'id');
        $this->assertCount(count(\App\Services\DemoCompany\Steps\BanksStep::BANKS), $banks);

        $emptyPages = [];
        foreach ($pages as $name => $list) {
            foreach ($banks as $bankId => $branch) {
                $this->app->forgetInstance('currentCompany');
                $response = $this->actingAs($owner)->get(route($name, ['company' => $companyId, 'financialInstitution' => $bankId]));
                $response->assertOk();
                $rows = data_get($response->viewData('page'), "props.{$list}");
                $this->assertIsArray($rows, "{$name} has no {$list} prop");
                if (count($rows) === 0) {
                    $emptyPages[] = "{$branch}: {$name}";
                }
            }
        }

        $this->assertSame([], $emptyPages, 'Facility pages of a demo bank that list nothing.');
    }

    /** A list page whose own list is empty is caught, even though every page carries the notifications. */
    public function test_the_shared_props_do_not_count_as_listed_rows(): void
    {
        $props = ['notificationMenu' => [['id' => 1], ['id' => 2], ['id' => 3]], 'rows' => []];

        $this->assertSame(3, $this->countItems($props, 0), 'counting every prop sees the notifications as rows');
        $this->assertSame(0, $this->countPageItems($props, ['notificationMenu']));
        $this->assertSame(2, $this->countPageItems(['rows' => [['id' => 7], ['id' => 8]]] + $props, ['notificationMenu']));
    }

    /** A page whose own list is empty is caught, even when its bank options grew with the company's data. */
    public function test_option_lists_do_not_count_as_listed_rows(): void
    {
        $options = array_keys((require base_path('tests/Fixtures/demo_company_exclusions.php'))['option_props']);
        $demo = $this->ownPropItems(['financialInstitutionBanks' => [['id' => 1], ['id' => 2]], 'transactions' => []], $options);
        $empty = $this->ownPropItems(['financialInstitutionBanks' => [], 'transactions' => []], $options);

        $this->assertFalse($this->listsMore($demo, $empty), 'the bank options are not rows');
        $this->assertTrue($this->listsMore($this->ownPropItems(['financialInstitutionBanks' => [], 'transactions' => [['id' => 9]]], $options), $empty));
        $this->assertTrue($this->listsMore($this->ownPropItems(['financialInstitutionBanks' => [['id' => 1]]], []), ['financialInstitutionBanks' => 0]), 'counted when not listed as options');
    }

    /** A screen that sends the user back (with or without a fail message) did not open the page. */
    public function test_a_redirect_is_a_refusal(): void
    {
        session()->flash('fail', 'This record belongs to another screen.');
        $refused = \Illuminate\Testing\TestResponse::fromBaseResponse(redirect('/somewhere'));
        $plainRedirect = \Illuminate\Testing\TestResponse::fromBaseResponse(redirect('/elsewhere'));
        $opened = \Illuminate\Testing\TestResponse::fromBaseResponse(response('ok'));

        $this->assertStringContainsString('This record belongs to another screen.', (string) $this->refusal('a.page', $refused));
        $this->assertStringContainsString('302', (string) $this->refusal('a.page', $plainRedirect));
        $this->assertNull($this->refusal('a.page', $opened));
        $this->assertNull($this->refusal('home.redirect', $plainRedirect, onlyRedirects: true), 'a page listed as one that only redirects');
        session()->flash('fail', 'Refused.');
        $this->assertNotNull($this->refusal('home.redirect', $refused, onlyRedirects: true), 'a listed redirect page still fails with a message');
    }

    /** @return array<string, Route> GET routes of a company, by name */
    private function companyPages(array $getWriters, array $notOpened): array
    {
        $pages = [];
        foreach (app('router')->getRoutes() as $route) {
            $name = $route->getName();
            if (! $name || ! in_array('GET', $route->methods(), true) || ! str_contains($route->uri(), '{company}')) {
                continue;
            }
            if (in_array($name, $getWriters, true) || array_filter($notOpened, fn ($pattern) => preg_match($pattern, $name))) {
                continue;
            }
            $pages[$name] = $route;
        }
        ksort($pages);

        return $pages;
    }

    /**
     * Up to five sets of the route's required parameters, from the demo company's own data:
     * - a record parameter (the controller action type-hints a model for it; Laravel matches
     *   {snake_name} to $camelName) is a record of the company; the last one is the record the
     *   page is about, an earlier one its parent, taken from the record's foreign key;
     * - a value parameter (a type, a source, a currency) is the record's own value when it has one
     *   (an internal transfer's type, an LG's source), otherwise the values the app offers.
     * Empty when a parameter cannot be given a real value (an upload run, a cached Excel row).
     *
     * @return array<int, array<string, int|string>>
     */
    private function parametersFor(Route $route, int $companyId): array
    {
        $required = array_values(array_diff($route->parameterNames(), ['locale', 'company'], $this->optionalParameters($route)));
        if ($required === []) {
            return [['company' => $companyId]];
        }

        $types = $this->modelParameters($route);
        $models = array_values(array_filter($required, fn ($parameter) => isset($types[$parameter])));
        foreach ($models as $parameter) {
            if (! Schema::hasColumn((new $types[$parameter])->getTable(), 'company_id')) {
                return [];
            }
        }

        // The records the page can be about, each with the record it was taken from.
        $pairs = [[['company' => $companyId], null]];
        if ($models !== []) {
            $last = end($models);
            $pairs = [];
            foreach ($types[$last]::query()->where('company_id', $companyId)->orderBy((new $types[$last])->getKeyName())->limit(5)->get() as $record) {
                $set = ['company' => $companyId, $last => $record->getKey()];
                foreach (array_slice($models, 0, -1) as $parent) {
                    $foreignKey = Str::snake(class_basename($types[$parent])).'_id';
                    $set[$parent] = $record->getAttribute($foreignKey)
                        ?? $types[$parent]::query()->where('company_id', $companyId)->value((new $types[$parent])->getKeyName());
                }
                if (! in_array(null, $set, true)) {
                    $pairs[] = [$set, $record];
                }
            }
        }

        // The value parameters.
        foreach (array_diff($required, $models) as $parameter) {
            $expanded = [];
            foreach ($pairs as [$set, $record]) {
                $values = $this->valuesFor($route->getName(), $parameter, $record, $companyId, $set);
                if ($values === []) {
                    return [];
                }
                foreach ($values as $value) {
                    $expanded[] = [$set + [$parameter => $value], $record];
                }
            }
            $pairs = array_slice($expanded, 0, 5);
        }

        return array_map(fn ($pair) => $pair[0], $pairs);
    }

    /** @return array<int, int|string> the real values a value parameter can take for this page */
    private function valuesFor(string $name, string $parameter, ?Model $record, int $companyId, array $set): array
    {
        $own = $record?->getAttribute(Str::snake($parameter));
        if (is_string($own) && $own !== '') {
            return [$own];
        }

        return match (true) {
            $parameter === 'type' && str_starts_with($name, 'notifications.') => array_slice(\App\Notification::visibleSubTypes(), 0, 5),
            $parameter === 'type' && str_starts_with($name, 'internal-money-transfers.') => [\App\Models\InternalMoneyTransfer::BANK_TO_BANK, \App\Models\InternalMoneyTransfer::SAFE_TO_SAFE],
            $parameter === 'type' => ['Customer', 'Supplier'],
            $parameter === 'source' && str_contains($name, 'guarantee') => DB::table('letter_of_guarantee_issuances')->where('company_id', $companyId)->distinct()->pluck('source')->all(),
            $parameter === 'source' && str_contains($name, 'credit') => DB::table('letter_of_credit_issuances')->where('company_id', $companyId)->distinct()->pluck('source')->all(),
            in_array($parameter, ['modelType', 'invoiceModelName'], true) => ['CustomerInvoice', 'SupplierInvoice'],
            $parameter === 'currency' => ['EGP', 'USD'],
            $parameter === 'modelId' => [(int) DB::table(Str::snake(Str::plural($set['modelType'] ?? 'CustomerInvoice')))->where('company_id', $companyId)->value('id')],
            $parameter === 'partnerId' => DB::table('money_received')->where('company_id', $companyId)->where('down_payment_type', \App\Models\MoneyReceived::DOWN_PAYMENT_OVER_CONTRACT)->distinct()->limit(1)->pluck('partner_id')->all(),
            $parameter === 'foreignExchangeRate' => DB::table('foreign_exchange_rates')->where('company_id', $companyId)->limit(1)->pluck('id')->all(),
            $parameter === 'downPaymentId' => DB::table('money_received')->where('company_id', $companyId)->whereNotNull('down_payment_type')->limit(1)->pluck('id')->all(),
            $parameter === 'page' => [\App\Support\Instructions\PageInstructions::CASH_EXPENSE_FORM],
            default => [],
        };
    }

    /** @return string[] */
    private function optionalParameters(Route $route): array
    {
        preg_match_all('/\{(\w+)\?\}/', $route->uri(), $matches);

        return $matches[1];
    }

    /** @return array<string, class-string<Model>> parameter name => model class, from the controller action's signature */
    private function modelParameters(Route $route): array
    {
        $action = $route->getActionName();
        if (! str_contains($action, '@')) {
            return [];
        }
        [$controller, $method] = explode('@', $action);
        if (! method_exists($controller, $method)) {
            return [];
        }

        $types = [];
        foreach ((new \ReflectionMethod($controller, $method))->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof \ReflectionNamedType && ! $type->isBuiltin() && is_subclass_of($type->getName(), Model::class)) {
                // Laravel binds {snake_name} to $camelName.
                $types[$parameter->getName()] = $type->getName();
                $types[Str::snake($parameter->getName())] = $type->getName();
            }
        }

        return $types;
    }

    private function isListPage(string $name): bool
    {
        return str_ends_with($name, '.index') || str_starts_with($name, 'view.');
    }

    /**
     * Why the page did not open, or null when it did. A redirect is a refusal too: the screens send
     * the user back with a `fail` or `error` message (or validation errors) when the record cannot
     * be shown, and a page that only redirects shows nothing. A page listed in pages_that_redirect
     * may redirect, but not with a message.
     */
    private function refusal(string $name, \Illuminate\Testing\TestResponse $response, bool $onlyRedirects = false): ?string
    {
        $status = $response->getStatusCode();
        if ($status >= 400) {
            $exception = $response->exception ? ' '.class_basename($response->exception).': '.mb_substr($response->exception->getMessage(), 0, 160) : '';

            return "{$name} answered {$status}{$exception}";
        }
        if ($response->isRedirect()) {
            $session = app('session.store');
            $message = $session->get('fail') ?? $session->get('error') ?? ($session->get('errors')?->first() ?: null);
            $session->forget(['fail', 'error', 'errors']);
            if ($onlyRedirects && $message === null) {
                return null;
            }

            return "{$name} answered {$status} to ".$response->headers->get('Location').($message ? " with \"{$message}\"" : '');
        }

        return null;
    }

    /**
     * How many items the Inertia page lists, in every list of records in its own props; null when
     * it is not an Inertia page. The props every page shares (menus, notifications) are left out,
     * or a page with an empty list would still count the notifications.
     */
    /**
     * @param  string[]  $optionProps
     * @return array<string, int>|null the items listed in each of the page's own props
     */
    private function listedItems(\Illuminate\Testing\TestResponse $response, array $optionProps): ?array
    {
        $page = $response->baseResponse instanceof \Illuminate\Http\Response ? $response->viewData('page') : null;

        return is_array($page) ? $this->ownPropItems($page['props'] ?? [], $optionProps) : null;
    }

    /**
     * @param  string[]  $optionProps
     * @return array<string, int>
     */
    private function ownPropItems(array $props, array $optionProps): array
    {
        $own = array_diff_key($props, array_flip([...array_keys(\Inertia\Inertia::getShared()), ...$optionProps]));

        return array_map(fn ($prop) => $this->countItems($prop, 0), $own);
    }

    /** One of the page's own props lists more for the demo than for the empty company. */
    private function listsMore(array $demoRows, array $emptyRows): bool
    {
        foreach ($demoRows as $prop => $count) {
            if ($count > ($emptyRows[$prop] ?? 0)) {
                return true;
            }
        }

        return false;
    }

    /** @param  string[]  $sharedKeys */
    private function countPageItems(array $props, array $sharedKeys): int
    {
        return $this->countItems(array_diff_key($props, array_flip($sharedKeys)), 0);
    }

    private function countItems(mixed $value, int $depth): int
    {
        if (! is_array($value) || $depth > 5) {
            return 0;
        }
        $count = array_is_list($value) && $value !== [] && is_array($value[0]) ? count($value) : 0;
        foreach ($value as $item) {
            $count += $this->countItems($item, $depth + 1);
        }

        return $count;
    }
}
