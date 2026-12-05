<?php

namespace Workbench\App\Http\Controllers;

use Brume\Form\Form;
use Brume\Grid\Actions\Feedback;
use Brume\Grid\Grid;
use Brume\Resource\Resource;
use Brume\Widgets\Fragment;
use Brume\Widgets\Table;
use Illuminate\Support\Facades\Storage;
use Workbench\App\Models\ShowcaseItem;
use Workbench\App\Models\StockImport;

/**
 * 匯入庫存: the form behind Grid 示範's toolbar DialogForm. The CSV holds `貨號,庫存` lines; saving
 * writes the stock of every known 貨號 and keeps the import as a record (listed by 「匯入紀錄」).
 * It is a resource of its own so the dialog gets the upload endpoint and the FormSaver; it is not in the menu.
 */
class StockImportController extends Resource
{
    protected string $model = StockImport::class;

    protected string $name = '庫存匯入';

    protected function grid(Grid $grid): void
    {
        $grid->column('file', '檔案')->primary();
        $grid->column('updated_count', '更新筆數')->numeric();
    }

    protected function form(Form $form): void
    {
        $form->id('stock-imports')->presentation('modal')->after(['list']);
        $form->file('file', 'CSV 檔')->accept(['text/csv', 'text/plain'])->maxSize(64)->directory('stock-imports')->required()
            ->help('每行一筆「貨號,庫存」，例如 SKU-12345,20；第一行可以是標題。');
        $form->text('note', '備註')->maxLength(200);
        $form->saved(fn (StockImport $import) => $this->apply($import));
    }

    /** Writes the stock of each known 貨號 in the file and records the counts on the import. */
    private function apply(StockImport $import): Feedback
    {
        $text = (string) Storage::disk(config('brume.uploads.disk', 'public'))->get($import->file);
        [$updated, $skipped] = [0, 0];

        foreach (preg_split('/\r\n|\r|\n/', trim($text)) ?: [] as $index => $line) {
            [$sku, $stock] = array_map(fn (?string $value) => trim((string) $value), str_getcsv($line, ',', '"', '')) + ['', ''];
            if ($index === 0 && ! ctype_digit($stock)) {
                continue; // a header line
            }
            if ($sku === '' || ! ctype_digit($stock)) {
                $skipped++;

                continue;
            }
            ShowcaseItem::query()->where('sku', $sku)->update(['stock' => (int) $stock]) > 0 ? $updated++ : $skipped++;
        }

        $import->forceFill(['updated_count' => $updated, 'skipped_count' => $skipped])->save();

        return Feedback::toast('success', "已更新 {$updated} 項商品的庫存".($skipped > 0 ? "，略過 {$skipped} 行" : ''));
    }

    /** 匯入紀錄 (the toolbar DialogTable): the newest imports, five per page. */
    public function log(): Table
    {
        $page = Fragment::requestedPage();
        $perPage = 5;
        $imports = StockImport::query()->latest('id')->skip(($page - 1) * $perPage)->take($perPage + 1)->get();

        return Table::make(
            ['at' => '時間', 'name' => '檔案', 'updated' => '更新', 'skipped' => '略過', 'note' => '備註'],
            $imports->take($perPage)->map(fn (StockImport $import) => [
                $import->created_at?->format('Y-m-d H:i') ?? '',
                basename($import->file),
                (string) $import->updated_count,
                (string) $import->skipped_count,
                $import->note ?? '',
            ])->all(),
        )->align('updated', 'end')->align('skipped', 'end')->empty('還沒有匯入紀錄。')
            ->page($page, $imports->count() > $perPage);
    }
}
