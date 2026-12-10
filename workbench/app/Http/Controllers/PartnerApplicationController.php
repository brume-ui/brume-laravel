<?php

namespace Workbench\App\Http\Controllers;

use Brume\Form\Conditions;
use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Resource\Resource;
use Carbon\CarbonInterface;
use Workbench\App\Models\PartnerApplication;

/**
 * 合作申請: the step form demo. Four steps (申請類型, 公司資料, 聯絡人與附件, 帳號設定); 公司資料 is a step only for
 * 企業 (the section's showWhen), and drafts are on. Create and edit open a page (steps() always does).
 */
class PartnerApplicationController extends Resource
{
    protected string $model = PartnerApplication::class;

    protected string $name = '合作申請';

    protected function grid(Grid $grid): void
    {
        $grid->title('合作申請')->description('分步表單示範：企業申請多一步公司資料，填到一半可以存草稿。')
            ->quickSearch('name', 'company_name', 'email')
            ->defaultSort('id', 'desc');

        $grid->column('name', '名稱')->primary();
        $grid->column('type', '申請類型')->label(['person' => ['個人', 'neutral'], 'company' => ['企業', 'accent']]);
        $grid->column('company_name', '公司名稱');
        $grid->column('email', 'Email');
        $grid->column('created_at', '申請時間')->display(fn (?CarbonInterface $value) => $value?->format('Y-m-d H:i'));
    }

    protected function form(Form $form): void
    {
        $creating = $form->record() === null;

        $form->steps();

        $form->section('申請類型', function (Form $form) {
            $form->radio('type', '申請類型')->options(PartnerApplication::TYPES)->default('person')->required();
            $form->text('name', '名稱')->required()->maxLength(80);
            $form->email('email', 'Email')->required()->maxLength(191);
        });

        $form->section('公司資料', function (Form $form) {
            $form->text('company_name', '公司名稱')->required()->maxLength(120);
            $form->text('tax_id', '統一編號')->required()->pattern('^[0-9]{8}$', '統一編號必須是 8 位數字。')->unique()
                ->help('8 位數字，同一個統一編號只能申請一次。');
        }, '只有企業申請需要填寫。', Conditions::eq(Conditions::root('type'), 'company'));

        $form->section('聯絡人與附件', function (Form $form) {
            $form->repeater('contacts', '聯絡人', function (Form $row) {
                $row->text('name', '姓名')->required()->maxLength(40);
                $row->tel('phone', '電話')->required();
            });
            $form->file('attachment', '附件')->accept(['application/pdf', 'text/plain'])->maxSize(512)
                ->directory('partner-applications')->help('PDF 或純文字檔，512 KB 以內。');
        });

        $form->section('帳號設定', function (Form $form) use ($creating) {
            $form->password('password', '登入密碼')->required($creating)->rules(['min:8']);
            // Checked against 登入密碼 and never stored. The rules sit here, not as `confirmed` on 登入密碼, so the error
            // shows on the field the user fixes (a server error stays until its own field changes).
            $form->password('password_confirmation', '確認密碼')->required($creating)->saveUsing(fn () => null)
                ->rules(['required_with:password', 'same:password'])
                ->messages(['required_with' => '請再輸入一次登入密碼。', 'same' => '兩次輸入的密碼不一致。']);
        });
    }
}
