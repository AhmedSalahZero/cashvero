<?php

namespace Tests\Feature;

use App\Enums\LgSources;
use App\Enums\LgTypes;
use App\Exports\LgImport\LgIssuanceLookupSheetExport;
use App\Models\Company;
use App\Support\LgImport\LgIssuanceImportTemplateService;
use Tests\TestCase;

class LgIssuanceImportRoutesTest extends TestCase
{
    public function test_lg_issuance_import_routes_are_registered(): void
    {
        $this->assertTrue(\Route::has('download.letter.of.guarantee.issuance.template'));
        $this->assertTrue(\Route::has('import.letter.of.guarantee.issuance'));
        $this->assertTrue(\Route::has('status.letter.of.guarantee.issuance.import'));
        $this->assertTrue(\Route::has('errors.letter.of.guarantee.issuance.import'));
    }

    public function test_template_columns_exist_for_all_sources(): void
    {
        foreach (array_keys(LgSources::getAll()) as $source) {
            $columns = LgIssuanceImportTemplateService::columnsBySource($source);
            $this->assertNotEmpty($columns);
            $this->assertContains('transaction_name', $columns);
            $this->assertContains('lg_type', $columns);
            $this->assertContains('issuance_date', $columns);
            $this->assertContains('partner_name', $columns);
            $this->assertContains('contract_name', $columns);
            $this->assertContains('purchase_order_number', $columns);
            $this->assertNotContains('partner_id', $columns);
            $this->assertNotContains('contract_id', $columns);
            $this->assertNotContains('purchase_order_id', $columns);
        }
    }

    public function test_the_activation_date_column_sits_right_before_the_issuance_date(): void
    {
        foreach (array_keys(LgSources::getAll()) as $source) {
            $columns = LgIssuanceImportTemplateService::columnsBySource($source);
            $this->assertSame(
                array_search('issuance_date', $columns, true) - 1,
                array_search('activation_date', $columns, true),
                $source
            );
        }
    }

    public function test_an_advance_payment_row_may_leave_the_activation_date_empty(): void
    {
        $this->assertArrayNotHasKey('activation_date', $this->rowErrors([
            'lg_type' => LgTypes::ADVANCED_PAYMENT_LGS,
            'issuance_date' => '2026-01-10',
            'activation_date' => null,
        ]));
    }

    public function test_an_activation_date_before_the_issuance_date_is_rejected(): void
    {
        $this->assertArrayHasKey('activation_date', $this->rowErrors([
            'lg_type' => LgTypes::ADVANCED_PAYMENT_LGS,
            'issuance_date' => '2026-01-10',
            'activation_date' => '2026-01-09',
        ]));
    }

    public function test_other_lg_types_ignore_the_activation_date(): void
    {
        $this->assertArrayNotHasKey('activation_date', $this->rowErrors([
            'lg_type' => LgTypes::BID_BOND,
            'issuance_date' => '2026-01-10',
            'activation_date' => '2026-01-09',
        ]));
    }

    public function test_a_row_whose_renewal_date_is_after_the_issuance_date_has_no_renewal_date_error(): void
    {
        $this->assertArrayNotHasKey('renewal_date', $this->rowErrors([
            'lg_type' => LgTypes::BID_BOND,
            'issuance_date' => '2026-01-10',
            'renewal_date' => '2026-01-11',
        ]));
    }

    public function test_a_row_whose_renewal_date_is_not_after_the_issuance_date_is_rejected(): void
    {
        foreach (['2026-01-10' => 'the same day', '2026-01-09' => 'the day before'] as $renewal => $why) {
            $errors = $this->rowErrors([
                'lg_type' => LgTypes::BID_BOND,
                'issuance_date' => '2026-01-10',
                'renewal_date' => $renewal,
            ]);

            $this->assertSame([__('Renewal Date Must Be Greater Than Issuance Date')], $errors['renewal_date'] ?? null, $why);
        }
    }

    public function test_a_row_without_a_renewal_date_is_rejected_once(): void
    {
        $errors = $this->rowErrors([
            'lg_type' => LgTypes::BID_BOND,
            'issuance_date' => '2026-01-10',
            'renewal_date' => null,
        ]);

        $this->assertSame(
            [trans('validation.required', ['attribute' => 'renewal date'])],
            $errors['renewal_date'] ?? null,
            'Only the "required" message, not "not a valid date" and not a second one for the order.'
        );
    }

    public function test_a_row_with_an_impossible_renewal_day_gets_one_message_not_two(): void
    {
        // 30 February fails `date`, and Carbon would roll it over to 2 March, before this issuance date.
        $errors = $this->rowErrors([
            'lg_type' => LgTypes::BID_BOND,
            'issuance_date' => '2026-03-10',
            'renewal_date' => '2026-02-30',
        ]);

        $this->assertCount(1, $errors['renewal_date'] ?? []);
    }

    public function test_an_advance_payment_row_renewal_date_must_be_after_its_activation_date(): void
    {
        $row = [
            'lg_type' => LgTypes::ADVANCED_PAYMENT_LGS,
            'issuance_date' => '2026-01-10',
            'activation_date' => '2026-04-10',
        ];

        $this->assertSame(
            [__('Renewal Date Must Be Greater Than Activation Date')],
            $this->rowErrors($row + ['renewal_date' => '2026-04-10'])['renewal_date'] ?? null
        );
        $this->assertSame(
            [__('Renewal Date Must Be Greater Than Activation Date')],
            $this->rowErrors($row + ['renewal_date' => '2026-02-15'])['renewal_date'] ?? null
        );
        $this->assertArrayNotHasKey('renewal_date', $this->rowErrors($row + ['renewal_date' => '2026-04-11']));
    }

    public function test_an_unactivated_advance_payment_row_is_compared_with_the_issuance_date_only(): void
    {
        $row = ['lg_type' => LgTypes::ADVANCED_PAYMENT_LGS, 'issuance_date' => '2026-01-10', 'activation_date' => null];

        $this->assertArrayNotHasKey('renewal_date', $this->rowErrors($row + ['renewal_date' => '2026-01-11']));
        $this->assertArrayHasKey('renewal_date', $this->rowErrors($row + ['renewal_date' => '2026-01-10']));
    }

    public function test_another_type_row_ignores_a_stale_activation_date_for_the_renewal_date(): void
    {
        $this->assertArrayNotHasKey('renewal_date', $this->rowErrors([
            'lg_type' => LgTypes::BID_BOND,
            'issuance_date' => '2026-01-10',
            'activation_date' => '2026-06-01',
            'renewal_date' => '2026-03-01',
        ]));
    }

    public function test_lookup_sheet_uses_display_values_not_keys(): void
    {
        $rows = (new LgIssuanceLookupSheetExport([
            'partner_name' => ['1' => 'Acme', '2' => 'Beta'],
        ]))->array();

        $this->assertSame(['partner_name'], $rows[0]);
        $this->assertSame(['Acme'], $rows[1]);
        $this->assertSame(['Beta'], $rows[2]);
    }

    public function test_template_to_canonical_mapping_contains_readable_fields(): void
    {
        $map = LgIssuanceImportTemplateService::templateToCanonicalColumnMap();
        $this->assertSame('partner_id', $map['partner_name']);
        $this->assertSame('contract_id', $map['contract_name']);
        $this->assertSame('purchase_order_id', $map['purchase_order_number']);
    }

    private function rowErrors(array $row): array
    {
        return LgIssuanceImportTemplateService::validateRow(new Company, LgSources::LG_FACILITY, $row);
    }
}
