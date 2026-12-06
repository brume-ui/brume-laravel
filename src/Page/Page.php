<?php

namespace Brume\Page;

use Brume\BrumeManager;
use Brume\Contracts\Renderable;
use Brume\Facades\Brume;
use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Grid\GridRouteRegistrar;
use Brume\Http\ErrorResponse;
use Brume\Metrics\Metric;
use Closure;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LogicException;
use Throwable;

/**
 * A page laid out freely in rows and columns: any number of widgets and forms and at most one Grid.
 * Return it from a controller action.
 */
class Page implements Renderable, Responsable
{
    protected ?string $description = null;

    /** @var list<PageNode> */
    protected array $rows = [];

    final public function __construct(protected string $title) {}

    public static function make(string $title): static
    {
        return new static($title);
    }

    public function description(string $text): static
    {
        $this->description = $text;

        return $this;
    }

    /**
     * Add rows. A Closure receives a new Row to fill; a Row is added as built; any other node
     * becomes the only, full-width column of a row of its own.
     */
    public function row(Closure|PageNode ...$rows): static
    {
        foreach ($rows as $row) {
            if ($row instanceof Closure) {
                $built = new Row;
                $row($built);
                $row = $built;
            } elseif (! $row instanceof Row) {
                $row = (new Row)->column(12, $row);
            }
            $this->rows[] = $row;
        }

        return $this;
    }

    /** One full-width column holding $nodes. */
    public function body(PageNode|Grid|Form ...$nodes): static
    {
        $this->rows[] = (new Row)->column(12, ...$nodes);

        return $this;
    }

    public function toSchema(Request $request): array
    {
        $context = new PageContext($request, title: $this->title);
        $body = array_map(fn (PageNode $row) => $row->toNode($context), $this->rows);
        $context->finish();

        return ['type' => 'page', 'title' => $this->title]
            + ($this->description !== null ? ['description' => $this->description] : [])
            + ['body' => $body]
            + ($context->gridSchema() !== null ? ['grid' => $context->gridSchema()] : []);
    }

    /**
     * The embedded Grid, or null when the page has none. Only finds it: nothing is queried.
     */
    public function embeddedGrid(Request $request): ?Grid
    {
        return $this->capture($request)->embeddedGrid();
    }

    /**
     * The page; on a Route::brumePage `_brume` endpoint (which runs the page action too), the
     * embedded Grid's answer to it (a page without a Grid answers those with a 404); on a range
     * switch (`X-Brume-Metric: <key>`), that one metric card. Every answer varies on the header.
     */
    public function toResponse($request)
    {
        if (GridRouteRegistrar::isEndpointRequest($request)) {
            $grid = $this->embeddedGrid($request);
            $response = $grid !== null ? $grid->toResponse($request) : ErrorResponse::make(__('brume::error.not_found.message'), 404);
        } elseif ($request->hasHeader(Metric::HEADER)) {
            $response = $this->metricResponse($request, (string) $request->header(Metric::HEADER));
        } else {
            $response = Brume::render($this)->toResponse($request);
        }
        $response->setVary(Metric::HEADER, false);

        return $response;
    }

    /**
     * A range switch: `{ schemaVersion, node }` with only card $key's data resolved, at the range
     * `metric[<key>]` asks (none: the default). 404 for no such card or one without ranges, 422 for
     * a range it does not offer, 500 (reported, no detail) when its data fails or the page's
     * declaration is wrong.
     */
    protected function metricResponse(Request $request, string $key): JsonResponse
    {
        try {
            $metric = $this->capture($request, $key)->capturedMetric();
        } catch (LogicException $e) {
            // A declaration error (a key used twice, say). The page itself throws it on a full load;
            // a switch answers it as JSON, like a failing card, so the client reverts with a toast.
            report($e);

            return ErrorResponse::make(__('brume::metric.failed'), 500);
        }
        if ($metric === null || ! $metric['ranged']) {
            return ErrorResponse::make(__('brume::error.not_found.message'), 404);
        }
        if (! $metric['offered']) {
            return ErrorResponse::make(__('brume::metric.invalid_range'), 422);
        }
        try {
            $node = ($metric['fill'])();
        } catch (Throwable $e) {
            report($e);

            return ErrorResponse::make(__('brume::metric.failed'), 500);
        }

        return new JsonResponse(['schemaVersion' => BrumeManager::SCHEMA_VERSION, 'node' => $node]);
    }

    /** A capture walk of the whole page (declaration checks included), looking for $metric if given. */
    private function capture(Request $request, ?string $metric = null): PageContext
    {
        $context = new PageContext($request, capture: true, title: $this->title, metricTarget: $metric);
        foreach ($this->rows as $row) {
            $row->toNode($context);
        }

        return $context;
    }
}
