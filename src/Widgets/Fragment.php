<?php

namespace Brume\Widgets;

use Brume\BrumeManager;
use Brume\Form\Form;
use Brume\Grid\Grid;
use Brume\Http\ErrorResponse;
use Brume\Page\PageContext;
use Brume\Page\PageNode;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * The answer of a lazy Modal or DialogTable route: JSON `{ schemaVersion, nodes, page?, hasMore? }`.
 * Only a request with `X-Brume-Fragment: 1` gets it; any other gets a 404. Nodes may not contain a
 * Grid, a Form, a lazy Modal or a DialogTable (declaration errors). Routes must sit inside the Brume
 * route group so `brume.auth` applies.
 *
 * The header check runs in toResponse(), i.e. after the route action has returned, so whatever the
 * action does before building the widgets also runs for a request that then gets the 404. Keep the
 * action cheap, or test `request()->header(Fragment::HEADER)` first. For DialogTable paging use
 * `Table::make(...)->page(Fragment::requestedPage(), $hasMore)`.
 */
final class Fragment implements Responsable
{
    public const HEADER = 'X-Brume-Fragment';

    /** The largest page number requestedPage() returns. */
    public const MAX_PAGE = 1_000_000;

    /** @var list<PageNode|Grid|Form> */
    private array $nodes;

    private ?int $page = null;

    private ?bool $hasMore = null;

    private function __construct(PageNode|Grid|Form ...$nodes)
    {
        $this->nodes = array_values($nodes);
    }

    public static function make(PageNode|Grid|Form ...$nodes): self
    {
        return new self(...$nodes);
    }

    /**
     * The `page` query parameter as a page number for a paging route: an integer from 1 to
     * MAX_PAGE. Missing, non-numeric, decimal, array, zero or negative input is page 1; a larger
     * value is clamped. Never throws, so a hand-edited URL cannot turn into a 500.
     */
    public static function requestedPage(?Request $request = null): int
    {
        $value = ($request ?? request())->query('page');
        if (! is_string($value) || preg_match('/^[0-9]+$/', $value) !== 1) {
            return 1;
        }

        return min(max((int) ltrim($value, '0') ?: 1, 1), self::MAX_PAGE);
    }

    /** Declare simple paging: this is page $page (1-based) and the server has $hasMore after it. */
    public function paginate(int $page, bool $hasMore): self
    {
        if ($page < 1) {
            throw new InvalidArgumentException("Fragment 的頁碼從 1 起算，收到 {$page}。");
        }
        $this->page = $page;
        $this->hasMore = $hasMore;

        return $this;
    }

    public function toResponse($request)
    {
        if ($request->header(self::HEADER) !== '1') {
            return ErrorResponse::make(__('brume::error.not_found.message'), 404)->setVary(self::HEADER, false);
        }

        $context = new PageContext($request);
        $nodes = $context->withinFragment(fn () => array_map(fn (PageNode|Grid|Form $node) => $context->node($node), $this->nodes));
        $context->finish();

        return response()
            ->json(['schemaVersion' => BrumeManager::SCHEMA_VERSION, 'nodes' => $nodes]
                + ($this->page !== null ? ['page' => $this->page, 'hasMore' => $this->hasMore] : []))
            ->setVary(self::HEADER, false);
    }
}
