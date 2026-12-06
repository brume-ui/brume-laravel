<?php

namespace Brume\Page;

use Brume\Contracts\Renderable;
use Brume\Facades\Brume;
use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Grid\GridRouteRegistrar;
use Brume\Http\ErrorResponse;
use Closure;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\Request;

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
        $context = new PageContext($request, capture: true, title: $this->title);
        foreach ($this->rows as $row) {
            $row->toNode($context);
        }

        return $context->embeddedGrid();
    }

    /**
     * The page, or, on a Route::brumePage `_brume` endpoint (which runs the page action too), the
     * embedded Grid's answer to it; a page without a Grid answers those with a 404.
     */
    public function toResponse($request)
    {
        if (GridRouteRegistrar::isEndpointRequest($request)) {
            $grid = $this->embeddedGrid($request);

            return $grid !== null ? $grid->toResponse($request) : ErrorResponse::make(__('brume::error.not_found.message'), 404);
        }

        return Brume::render($this)->toResponse($request);
    }
}
