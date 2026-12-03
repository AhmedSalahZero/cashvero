<?php

namespace App\Services\DemoCompany\Steps;

use App\Models\Contract;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Services\DemoCompany\DemoContext;
use App\Services\DemoCompany\DemoNames;
use Carbon\CarbonImmutable;

/**
 * Customer and supplier contracts with their sales / purchase orders and execution phases, in
 * every status: running, running and against (assigned to the overdraft against assignment of
 * contracts later), finished; one is executed monthly (no orders); one is in USD.
 *
 * Saved in context: contracts.Customer / contracts.Supplier =>
 *   [['id', 'code', 'name', 'partner_id', 'currency', 'amount', 'orders' => [['id', 'number', 'amount']]], ...]
 */
class ContractsStep implements DemoStep
{
    public function name(): string
    {
        return 'Customer and supplier contracts with sales and purchase orders';
    }

    public function covers(): array
    {
        return ['contracts.store', 'contract.mark.as.finished', 'lending.information.apply.for.against.assignment.of.contract', 'contract.mark.as.running.and.against'];
    }

    public function run(DemoContext $context): void
    {
        $this->contracts($context, 'Customer', $context->get('partners.customers'), $context->count('customer_contracts'));
        $this->contracts($context, 'Supplier', $context->get('partners.suppliers'), $context->count('supplier_contracts'));
        $this->assignToOverdraft($context);
        $this->markPledged($context);
    }

    /**
     * The second customer contract is pledged to a bank outside the overdraft: marked running and
     * against with the button on the contracts list.
     */
    private function markPledged(DemoContext $context): void
    {
        $contract = $context->get('contracts.Customer')[1];
        $context->client->send('PUT', 'contract.mark.as.running.and.against', $context->companyRoute(['contract' => $contract['id'], 'type' => 'Customer']));
    }

    /**
     * The first customer contract is assigned to the bank as collateral for the overdraft against
     * assignment of contracts (its status becomes running and against).
     */
    private function assignToOverdraft(DemoContext $context): void
    {
        $overdraft = $context->get('overdrafts.assignment');
        $contract = $context->get('contracts.Customer')[0];
        $date = $context->openingDate->addDays(65)->min($context->today->subDay());

        $context->client->post('lending.information.apply.for.against.assignment.of.contract', $context->companyRoute([
            'financialInstitution' => $overdraft['fi'],
            'odAgainstAssignmentOfContract' => $overdraft['id'],
        ]), [
            'contract_id_create' => $contract['id'],
            'customer_id_create' => $contract['partner_id'],
            'assignment_date_create' => $date->format('Y-m-d'),
            'lending_rate_create' => 70,
        ]);
    }

    private function contracts(DemoContext $context, string $type, array $partners, int $count): void
    {
        $projects = DemoNames::PROJECTS;

        for ($i = 0; $i < $count; $i++) {
            $partnerId = $partners[$i % count($partners)];
            $currency = $i === 1 ? 'USD' : 'EGP';
            $monthly = $i === 2;
            $start = $context->openingDate->subMonths($i % 4)->addDays(3 * $i);
            $end = $start->addMonths(12 + 3 * ($i % 3));
            $amount = $currency === 'USD' ? $context->amount(150000, 600000, 5000) : $context->amount(3000000, 30000000, 50000);
            $name = ($type === 'Customer' ? '' : 'Supply - ').$projects[$i % count($projects)];
            $code = ($type === 'Customer' ? 'C-' : 'S-').$start->format('Y').'-'.str_pad((string) ($i + 1), 3, '0', STR_PAD_LEFT);

            $payload = [
                'name' => $name,
                'code' => $code,
                'partner_id' => $partnerId,
                'start_date' => $start->format('Y-m-d'),
                'end_date' => $end->format('Y-m-d'),
                'amount' => $amount,
                'is_monthly_executed' => $monthly ? 1 : 0,
                'currency' => $currency,
                'exchange_rate' => $context->rate($currency, $start),
                'company_id' => $context->company->id,
                'model_type' => $type,
            ];

            if (! $monthly) {
                $payload[$type === 'Customer' ? 'salesOrders' : 'purchasesOrders'] = $this->orders($context, $type, $code, $amount, $start, $end, $i);
            }

            $context->client->post('contracts.store', $context->companyRoute(['type' => $type]), $payload);

            $contract = Contract::query()->where('company_id', $context->company->id)->where('code', $code)->firstOrFail();
            $orderModel = $type === 'Customer' ? SalesOrder::class : PurchaseOrder::class;
            $numberColumn = $type === 'Customer' ? 'so_number' : 'po_number';
            $orders = $orderModel::query()->where('contract_id', $contract->id)->orderBy('id')->get()
                ->map(fn ($order) => ['id' => $order->id, 'number' => $order->{$numberColumn}, 'amount' => (float) $order->amount])->all();

            $context->push("contracts.{$type}", [
                'id' => $contract->id, 'code' => $code, 'name' => $name, 'partner_id' => $partnerId, 'currency' => $currency,
                'amount' => $amount, 'orders' => $orders, 'start' => $start,
            ]);
        }

        // The oldest one is done.
        $finished = $context->get("contracts.{$type}")[$count - 1];
        $context->client->send('PUT', 'contract.mark.as.finished', $context->companyRoute(['contract' => $finished['id'], 'type' => $type]));
    }

    /** One to three orders; each runs in up to three phases (percentages adding up to 100). */
    private function orders(DemoContext $context, string $type, string $code, float $amount, CarbonImmutable $start, CarbonImmutable $end, int $index): array
    {
        $numberKey = $type === 'Customer' ? 'so_number' : 'po_number';
        $orderCount = 1 + $index % 3;
        $orders = [];
        $left = $amount;

        for ($o = 1; $o <= $orderCount; $o++) {
            $orderAmount = $o === $orderCount ? $left : round($amount / $orderCount, -3);
            $left -= $orderAmount;
            $row = ['id' => 0, 'amount' => $orderAmount, $numberKey => ($type === 'Customer' ? 'SO-' : 'PO-').$code.'-'.$o];

            $phases = [[40, 0, 3], [35, 3, 6], [25, 6, 9]];
            for ($p = 1; $p <= 5; $p++) {
                [$percentage, $fromMonth, $toMonth] = $phases[$p - 1] ?? [0, null, null];
                $row["execution_percentage_{$p}"] = $percentage;
                $row["start_date_{$p}"] = $fromMonth === null ? '' : $start->addMonths($fromMonth)->format('Y-m-d');
                $row["end_date_{$p}"] = $toMonth === null ? '' : $start->addMonths($toMonth)->min($end)->format('Y-m-d');
                $row["collection_days_{$p}"] = $percentage ? [30, 45, 60][$p - 1] : 0;
            }
            $orders[] = $row;
        }

        return $orders;
    }
}
