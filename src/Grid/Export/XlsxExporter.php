<?php

namespace Brume\Grid\Export;

use Brume\Grid\Column;
use Brume\Grid\Grid;
use Brume\Grid\GridQuery;
use Brume\OperationLog\OperationLogger;
use Brume\Permissions\Permissions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\LazyCollection;
use Illuminate\Validation\ValidationException;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Answers endpoints.export: an .xlsx of the grid's exportable columns, for export_scope
 * - all (or any other value): every row matching the current search and filters, read 500 at a time;
 * - page: the page the list shows;
 * - selected: the rows of ids[] among those (an id the list could not show is skipped), at most
 *   the grid's largest page of them, as the selection only ever holds rows of the shown page.
 * Rows come in the list's order. Text is always written as text, never as a formula. The first
 * row is checked before the response starts; an error later on ends the file with a 匯出中斷 row. When
 * the stream ends, interrupted or not, the operation log gets an `export` row with the scope, the
 * applied filters, the search and the number of rows written.
 *
 * @internal
 */
class XlsxExporter
{
    public const CONTENT_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /**
     * @throws ValidationException when ids[] holds more ids than the largest page
     */
    public function stream(Grid $grid, Request $request): StreamedResponse
    {
        try {
            return $this->prepareStream($grid, $request);
        } catch (Throwable $error) {
            app(OperationLogger::class)->failed('export', $request);
            throw $error;
        }
    }

    private function prepareStream(Grid $grid, Request $request): StreamedResponse
    {
        $state = GridQuery::fromRequest($request, $grid);
        $columns = $grid->exportColumns();

        $rows = match ($request->query('export_scope')) {
            'page' => $grid->currentPage($state)->getCollection(),
            'selected' => $this->selected($grid, $state, $request),
            default => $grid->queryFor($state)->lazy(500),
        };

        // Once streaming starts the 200 is sent, so a misconfigured column ($hidden, a value that is
        // no scalar) fails here, on the first row, as an ordinary error response.
        $first = $rows instanceof LazyCollection ? $grid->queryFor($state)->first() : collect($rows)->first();

        if ($first !== null) {
            $this->values($columns, $first);
        }

        $headings = $grid->exportHeadings();
        $filename = $grid->exportFilename();
        $log = app(OperationLogger::class)->guard(fn () => $this->logContext($grid, $state, $request));

        $write = function () use ($columns, $headings, $rows): ?int {
            $interrupted = false;
            $count = 0;
            $writer = new Writer;
            $writer->openToFile('php://output');
            // The style sits on each cell: OpenSpout 5 rows carry no style of their own.
            $bold = $this->headingStyle();
            $writer->addRow(new Row(
                array_map(fn (string $heading) => new Cell\StringCell($heading, $bold), $headings),
            ));

            try {
                foreach ($rows as $model) {
                    $writer->addRow(new Row(array_map($this->cell(...), $this->values($columns, $model))));
                    $count++;
                }
            } catch (Throwable $e) {
                $interrupted = true;
                // Too late for an error response: log it and end the file with a row saying so. The
                // message (SQL, paths…) goes in the file only with APP_DEBUG; the log always has it.
                Log::error('Brume 匯出 Excel 時中斷：'.$e->getMessage(), ['exception' => $e]);
                $notice = app()->hasDebugModeEnabled()
                    ? __('brume::grid.export.interrupted', ['message' => $e->getMessage()])
                    : __('brume::grid.export.interrupted_generic');
                $writer->addRow(new Row([new Cell\StringCell($notice, null)]));
            }

            $writer->close();

            return $interrupted ? null : $count;
        };

        return new StreamedResponse(function () use ($write, $log, $request) {
            $logger = app(OperationLogger::class);
            try {
                $count = $write();
            } catch (Throwable $error) {
                $logger->failed('export', $request, context: $log ?? []);
                throw $error;
            }
            if ($count === null) {
                $logger->failed('export', $request, context: $log ?? []);
            } elseif ($log !== null) {
                $log['count'] = $log['changes']['count'] = $count;
                $logger->record('export', $log);
            }
        }, 200, [
            'Content-Type' => self::CONTENT_TYPE,
            'Content-Disposition' => $this->disposition($filename),
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * The `export` row's context but the count, read while the request is being answered (the stream runs later).
     *
     * @return array{resource: ?string, permission: ?string, user: mixed, changes: array<string, mixed>}
     */
    protected function logContext(Grid $grid, GridQuery $state, Request $request): array
    {
        $scope = $request->query('export_scope');

        return app(OperationLogger::class)->routeContext($request->route() instanceof Route ? $request->route() : null) + [
            'user' => app(Permissions::class)->user(),
            'operation_id' => $request->attributes->get('brume.operation_id'),
            'scope' => in_array($scope, ['page', 'selected'], true) ? $scope : 'all',
            'changes' => [
                'scope' => in_array($scope, ['page', 'selected'], true) ? $scope : 'all',
                'filters' => $grid->filters()->applied($state->filters, $state->scope),
            ] + ($state->q !== null ? ['search' => $state->q] : []),
        ];
    }

    /**
     * @return iterable<Model>
     */
    protected function selected(Grid $grid, GridQuery $state, Request $request): iterable
    {
        $lookup = $grid->rows();
        $given = $request->query('ids');
        $ids = is_array($given) ? array_values(array_unique(array_filter(
            array_map(fn (mixed $id) => $lookup->normalizeId($id), $given),
            fn (int|string|null $id) => $id !== null,
        ))) : [];

        if (count($ids) > ($max = $grid->maxBatchSize())) {
            throw ValidationException::withMessages(['ids' => __('brume::grid.export.too_many', ['max' => $max])]);
        }

        return $ids === [] ? [] : $grid->queryFor($state)->whereKey($ids)->get()->unique();
    }

    /**
     * @param  list<Column>  $columns
     * @return list<string|int|float|bool|null>
     */
    protected function values(array $columns, Model $model): array
    {
        return array_map(fn (Column $column) => $column->exportValue($model), $columns);
    }

    /** Bold headings: OpenSpout 5 styles are immutable (`withFontBold`), 4 has a setter. */
    private function headingStyle(): Style
    {
        $style = new Style;

        return method_exists($style, 'withFontBold') ? $style->withFontBold(true) : $style->setFontBold();
    }

    /**
     * A string is always a StringCell: Cell::fromValue() would turn "=..." into a formula.
     */
    protected function cell(string|int|float|bool|null $value): Cell
    {
        return is_string($value) && $value !== '' ? new Cell\StringCell($value, null) : Cell::fromValue($value);
    }

    /**
     * attachment with an ASCII fallback name and the UTF-8 name in RFC 5987's filename*.
     */
    protected function disposition(string $filename): string
    {
        // One "_" per character (not per byte) outside printable ASCII, and for " \ %.
        $fallback = preg_replace('/[^\x20-\x7E]|["\\\\%]/u', '_', $filename) ?? 'export.xlsx';

        return sprintf('attachment; filename="%s"; filename*=UTF-8\'\'%s', $fallback, rawurlencode($filename));
    }
}
