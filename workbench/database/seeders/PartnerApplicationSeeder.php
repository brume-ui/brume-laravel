<?php

namespace Workbench\Database\Seeders;

use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Workbench\App\Models\PartnerApplication;

/**
 * 合作申請: three invented applications (two 企業, one 個人). Also run by the e2e-only
 * /admin/_demo/partner-applications/reset route, which empties the table first.
 */
class PartnerApplicationSeeder extends Seeder
{
    /** The seeded 企業 application the step-form e2e edits; its 統一編號 is taken. */
    public const COMPANY_TAX_ID = '24681357';

    public function run(): void
    {
        $at = CarbonImmutable::parse('2026-12-01 10:00:00');
        $password = Hash::make('partner1234');

        $rows = [
            [
                'type' => 'company', 'name' => '林小雨', 'email' => 'rain@example.test',
                'company_name' => '晨曦文創有限公司', 'tax_id' => self::COMPANY_TAX_ID,
                'contacts' => [['name' => '林小雨', 'phone' => '02-2345-6789'], ['name' => '周以安', 'phone' => '0912-000-111']],
            ],
            [
                'type' => 'person', 'name' => '陳大河', 'email' => 'river@example.test',
                'company_name' => null, 'tax_id' => null,
                'contacts' => [['name' => '陳大河', 'phone' => '0933-222-333']],
            ],
            [
                'type' => 'company', 'name' => '吳思齊', 'email' => 'mist@example.test',
                'company_name' => '山嵐整合行銷股份有限公司', 'tax_id' => '13572468',
                'contacts' => [],
            ],
        ];

        foreach ($rows as $index => $row) {
            PartnerApplication::query()->forceCreate($row + [
                'password' => $password,
                'created_at' => $at->addDays($index),
                'updated_at' => $at->addDays($index),
            ]);
        }
    }
}
