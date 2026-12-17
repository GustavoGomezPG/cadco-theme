<?php

declare(strict_types=1);

namespace CADCO\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Incomplete rows are held back rather than blocking the whole workbook.
 *
 * A row whose only problems are blank cells (Tier C) is set aside: it is not
 * created, not updated, and -- if the product is already on the site -- not
 * trashed either. Everything else imports. Tier A and B problems still block.
 */
final class HoldTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../inc/import/field-map.php';
        require_once __DIR__ . '/../../inc/import/class-cadco-import-normaliser.php';
        require_once __DIR__ . '/../../inc/import/class-cadco-import-issue.php';
        require_once __DIR__ . '/../../inc/import/class-cadco-import-report.php';
        require_once __DIR__ . '/../../inc/import/class-cadco-import-validator.php';
        require_once __DIR__ . '/../../inc/import/class-cadco-import-plan.php';
        require_once __DIR__ . '/../../inc/import/class-cadco-import-planner.php';
        require_once __DIR__ . '/../../inc/import/class-cadco-import-media.php';
        require_once __DIR__ . '/../../inc/import/class-cadco-import-media-plan.php';
    }

    public function test_a_row_with_only_blank_cells_is_held_and_the_rest_imports(): void
    {
        $rows   = [self::row(), self::incomplete()];
        $report = \CADCO_Import_Validator::validate($rows);
        $split  = \CADCO_Import_Validator::hold_incomplete($rows, $report);

        self::assertTrue($report->passed(), 'held rows must not block the workbook');
        self::assertSame(0, $report->count());
        self::assertSame(['BLC-113'], array_column($split['rows'], 'Model #'));
        self::assertSame(['XAFT-03HS-LD(120)'], array_column($split['held'], 'Model #'));
        self::assertCount(1, $report->held());
        self::assertSame('Certifications', $report->held()[0]->column);
    }

    public function test_a_row_missing_its_upc_is_held(): void
    {
        $rows   = [self::row(), self::incomplete(['Certifications' => 'ETL', 'UPC#' => ''])];
        $report = \CADCO_Import_Validator::validate($rows);
        $split  = \CADCO_Import_Validator::hold_incomplete($rows, $report);

        self::assertTrue($report->passed());
        self::assertCount(1, $split['held']);
    }

    public function test_tier_a_problems_still_block_and_nothing_is_held(): void
    {
        $rows = [
            self::row(),
            self::row(['__row' => 3]),            // duplicate model: Tier A
            self::incomplete(),
        ];
        $report = \CADCO_Import_Validator::validate($rows);
        $split  = \CADCO_Import_Validator::hold_incomplete($rows, $report);

        self::assertFalse($report->passed());
        self::assertSame([], $split['held']);
        self::assertCount(3, $split['rows']);
        self::assertSame([], $report->held());
        self::assertArrayHasKey('C', $report->by_tier(), 'the blank cell is still reported with the blocking issues');
    }

    public function test_held_issues_stay_in_the_csv_worklist(): void
    {
        $rows   = [self::row(), self::incomplete()];
        $report = \CADCO_Import_Validator::validate($rows);
        \CADCO_Import_Validator::hold_incomplete($rows, $report);

        self::assertStringContainsString('Certifications', $report->to_csv());
        self::assertStringContainsString('held back', $report->to_csv());
    }

    public function test_a_held_row_already_on_the_site_is_neither_updated_nor_trashed(): void
    {
        $held = self::incomplete();
        $plan = \CADCO_Import_Planner::plan([self::row()], [
            self::current(7, 'BLC-113', '654796-52113-5', \CADCO_Import_Planner::hash(self::row())),
            self::current(9, 'XAFT-03HS-LD(120)', '654796-55137-8', 'old'),
        ], [], [$held]);

        self::assertSame(0, $plan->counts()['trash']);
        self::assertSame(0, $plan->counts()['update']);
        self::assertSame(1, $plan->counts()['held']);
        self::assertSame([['sku' => 'XAFT-03HS-LD(120)', 'post_id' => 9]], $plan->helds());
    }

    public function test_a_held_row_matched_by_upc_is_protected_too(): void
    {
        $plan = \CADCO_Import_Planner::plan([self::row()], [
            self::current(7, 'BLC-113', '654796-52113-5', \CADCO_Import_Planner::hash(self::row())),
            self::current(9, 'XAFT-03HS-LD-OLD', '654796-55137-8', 'old'),
        ], [], [self::incomplete()]);

        self::assertSame(0, $plan->counts()['trash']);
        self::assertSame(0, $plan->counts()['rename']);
        self::assertSame(9, $plan->helds()[0]['post_id']);
    }

    public function test_a_held_row_not_on_the_site_is_not_created(): void
    {
        $plan = \CADCO_Import_Planner::plan([self::row()], [], [], [self::incomplete()]);

        self::assertSame(1, $plan->counts()['create']);
        self::assertSame('BLC-113', $plan->creates()[0]['row']['Model #']);
        self::assertSame([['sku' => 'XAFT-03HS-LD(120)', 'post_id' => 0]], $plan->helds());
    }

    public function test_the_media_plan_remembers_which_models_are_held(): void
    {
        $media = \CADCO_Import_Media_Plan::build([self::row()], 'cadcoltd232.sharepoint.com')->holding(['XAFT-03HS-LD(120)', '']);

        self::assertSame(['XAFT-03HS-LD(120)'], $media->held());
    }

    private static function incomplete(array $overrides = []): array
    {
        return self::row($overrides + [
            '__row'          => 27,
            'UPC#'           => '654796-55137-8',
            'Model #'        => 'XAFT-03HS-LD(120)',
            'Certifications' => '',
        ]);
    }

    private static function current(int $id, string $sku, string $upc, string $hash): array
    {
        return ['post_id' => $id, 'sku' => $sku, 'upc' => $upc, 'hash' => $hash];
    }

    private static function row(array $overrides = []): array
    {
        return $overrides + [
            '__sheet'                                 => 'CONVECTION OVENS',
            '__row'                                   => 2,
            'UPC#'                                    => '654796-52113-5',
            'Model #'                                 => 'BLC-113',
            'Product Name'                            => 'Half Size Convection Oven',
            'Brand Name'                              => 'Cadco',
            'Type'                                    => 'Bakerlux Classic',
            'Lead Time'                               => '1-3 business days',
            'Primary Description'                     => 'Half size convection oven',
            'Supplier Specifications - Bullet Points' => '•Heavy duty',
            'Specialties'                             => '•Hotels',
            'Height'                                  => '18.3',
            'Width'                                   => '23.6',
            'Depth'                                   => '26.375',
            'Weight'                                  => '51',
            'Material'                                => 'Stainless Steel',
            'Color'                                   => 'Stainless',
            'Voltage'                                 => '120',
            'Wattage'                                 => '1440',
            'Amps'                                    => '12',
            'Plug Type'                               => 'NEMA 5-15P',
            'Certifications'                          => 'NSF',
            'Freight Class'                           => '200',
            '(UPS/FedEx or LTL?)'                     => 'LTL',
            'Package Height'                          => '21',
            'Package Width'                           => '28',
            'Package Length'                          => '31',
            'Package Weight'                          => '70',
            'Country Of Origin'                       => 'IT',
            'Affected by Prop 65 Yes or No'           => 'yes',
            'Parent Product'                          => '',
        ];
    }
}
