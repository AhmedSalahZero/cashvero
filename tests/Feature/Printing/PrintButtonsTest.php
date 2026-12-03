<?php

namespace Tests\Feature\Printing;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * * زرار الطباعة في الصفحات اللي كانت ناقصاه .
 *
 * * كل صفحة ليها feature test بيتأكد إن الـ controller بيبعت رابط الطباعة
 * * و إن الورقة صح . الـ test ده بيتأكد إن الصفحة نفسها بتعرض الزرار ده
 * * و بتفتحه في tab جديد ، و إن زرار window.print() القديم مارجعش .
 */
class PrintButtonsTest extends TestCase
{
    public static function pages(): array
    {
        return [
            'Aging' => ['Aging/Result.vue', 'printUrl'],
            'Collection / Payment Effectiveness' => ['CollectionEffectiveness/Result.vue', 'printUrl'],
            'Company and Contract Cash Flow' => ['CashFlowReport/Result.vue', 'urls.print'],
            'Consolidated Cash Flow' => ['ConsolidatedCashFlowReport/Result.vue', 'urls.print'],
            'Customer / Supplier statement' => ['Balances/Statement.vue', 'printUrl'],
            'Customer / Supplier balances' => ['Balances/Index.vue', 'printHref'],
            'Taxes & Insurance' => ['Statements/TaxesInsurance/Index.vue', 'urls.print'],
            'Leasing Contract statement' => ['LeasingContract/Statement.vue', 'printUrl'],
            'Medium Term Loan statement' => ['MediumTermLoan/Statement.vue', 'printUrl'],
        ];
    }

    #[DataProvider('pages')]
    public function test_the_page_offers_the_print_sheet_in_a_new_tab(string $page, string $source): void
    {
        $vue = file_get_contents(resource_path('js/Pages/'.$page));

        $this->assertStringContainsString("\$t('🖨️ Print')", $vue);
        $this->assertStringContainsString('target="_blank"', $vue);
        $this->assertMatchesRegularExpression('/:(href|action)="'.preg_quote($source, '/').'"/', $vue);
        $this->assertStringNotContainsString('window.print()', $vue);
    }
}
