<?php

namespace Brume\Http\Controllers;

use Brume\Form\FormSaver;
use Brume\Grid\Actions\ActionRunner;
use Brume\Grid\Editing\CellUpdater;
use Brume\Grid\Export\XlsxExporter;
use Brume\Grid\Grid;
use Brume\Grid\GridRouteRegistrar;
use Brume\Grid\Ordering\ReorderConflict;
use Brume\Grid\Ordering\Reorderer;
use Brume\Http\ErrorResponse;
use Brume\Http\Middleware\HandleGridEndpoint;
use Brume\OperationLog\OperationLogger;
use Brume\Options\OptionContext;
use Brume\Pages\ErrorPage;
use Brume\Permissions\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Answers the `_brume` endpoints of a Route::brumeGrid page with the Grid the page action returned
 * (called from Grid::toResponse()). A grid that declares nothing for an endpoint gets a JSON 404.
 */
class GridEndpointController
{
    public function handle(Grid $grid, Request $request): Response
    {
        $request->attributes->set(HandleGridEndpoint::HANDLED, true);
        HandleGridEndpoint::takeArgument($request->route(), $request);
        $argument = $request->attributes->get(HandleGridEndpoint::ARGUMENT);

        $endpoint = $request->route()->getAction(GridRouteRegistrar::ACTION_KEY);
        $observe = in_array($endpoint, ['cell', 'reorder'], true);
        try {
            $response = match ($endpoint) {
                'quick-create' => $this->quickCreate($grid, $request),
                'action' => $this->action($grid, $request, (string) $argument),
                'cell' => $this->cell($grid, $request, (string) $argument),
                'export' => $this->export($grid, $request),
                'options' => $this->options($grid, $request, (string) $argument),
                'reorder-items' => $this->reorderItems($grid),
                'reorder' => $this->reorder($grid, $request),
            };
        } catch (\Throwable $error) {
            if ($observe) {
                app(OperationLogger::class)->failed($endpoint, $request);
            }
            throw $error;
        }
        if ($observe && ! $response->isSuccessful()) {
            app(OperationLogger::class)->failed($endpoint, $request);
        }

        return $response;
    }

    public function quickCreate(Grid $grid, Request $request): JsonResponse
    {
        $form = $grid->quickForm();
        if ($form === null) {
            return $this->unavailable();
        }
        try {
            return new JsonResponse(app(FormSaver::class)->save($form, null, $request, 'quick_create'));
        } catch (ValidationException $e) {
            return ErrorResponse::make($e->getMessage(), $e->status, $e->errors());
        }
    }

    /**
     * The ActionResponse of the row, batch or tool action keyed $action.
     */
    public function action(Grid $grid, Request $request, string $action): JsonResponse
    {
        return app(ActionRunner::class)->run($grid, $request, $action);
    }

    /**
     * The CellUpdateResponse of the inline edit of row $id.
     */
    public function cell(Grid $grid, Request $request, string $id): JsonResponse
    {
        if (! $grid->editsInline()) {
            return $this->unavailable();
        }

        // The cell route needs only view (R6): refused before the body is read when the user may
        // edit none of the columns; CellUpdater checks the one the body names.
        $permissions = app(Permissions::class);
        $user = $permissions->user();
        $route = $request->route() instanceof Route ? $request->route() : null;
        if (array_filter($grid->editableColumns(), fn ($column) => $permissions->permitsColumn($user, $column, $route)) === []) {
            return ErrorResponse::make(ErrorPage::forbidden()->title(), 403);
        }

        try {
            return new JsonResponse(app(CellUpdater::class)->update($grid, $request, $id));
        } catch (ValidationException $e) {
            return ErrorResponse::make($e->getMessage(), $e->status, $e->errors());
        } catch (NotFoundHttpException $e) {
            return ErrorResponse::make($e->getMessage(), 404);
        } catch (AccessDeniedHttpException) {
            return ErrorResponse::make(ErrorPage::forbidden()->title(), 403);
        }
    }

    /**
     * The .xlsx download of all, the current page's or the selected rows (XlsxExporter).
     */
    public function export(Grid $grid, Request $request): Response
    {
        if (! $grid->isExportable()) {
            return $this->unavailable();
        }

        try {
            return app(XlsxExporter::class)->stream($grid, $request);
        } catch (ValidationException $e) {
            return ErrorResponse::make($e->getMessage(), $e->status, $e->errors());
        }
    }

    /**
     * The OptionsResponse of the remote filter keyed $source.
     */
    public function options(Grid $grid, Request $request, string $source): JsonResponse
    {
        if (($declared = $grid->filters()->optionSource($source)) !== null) {
            return new JsonResponse($declared->response(new OptionContext(null), $request->query(), true));
        }
        $options = $grid->filters()->remoteOptions($source);

        return $options !== null ? new JsonResponse($options->respond($request)) : $this->unavailable();
    }

    /**
     * The ReorderItemsResponse of an orderable() grid: every row of its query, in order.
     */
    public function reorderItems(Grid $grid): JsonResponse
    {
        $ordering = $grid->ordering();

        // A tree has no 調整順序 dialog.
        if ($ordering === null || $ordering['mode'] === 'tree') {
            return $this->unavailable();
        }

        try {
            return new JsonResponse(app(Reorderer::class)->items($grid));
        } catch (ValidationException $e) {
            return ErrorResponse::make($e->getMessage(), $e->status, $e->errors());
        }
    }

    /**
     * A ReorderMoveRequest { id, before?, after? } answered with a ReorderResponse { undo? }, or a
     * ReorderListRequest { ids } answered with {}. A row that left the grid's query, or a list
     * that is not exactly its rows, is a 409. A tree takes moves only, each naming its parent.
     */
    public function reorder(Grid $grid, Request $request): JsonResponse
    {
        if ($grid->ordering() === null) {
            return $this->unavailable();
        }

        $reorderer = app(Reorderer::class);

        try {
            if ($request->exists('ids')) {
                if ($grid->ordering()['mode'] === 'tree') {
                    throw ValidationException::withMessages(['ids' => __('brume::grid.reorder.tree_list')]);
                }

                $ids = $request->input('ids');

                if (! is_array($ids) || ! array_is_list($ids)) {
                    throw ValidationException::withMessages(['ids' => __('brume::grid.reorder.ids')]);
                }

                $reorderer->saveList($grid, $ids);
                $this->logReorder($grid, $request, null);

                return new JsonResponse((object) []);
            }

            $undo = $reorderer->move($grid, $request->all());
            $this->logReorder($grid, $request, $request->input('id'));

            return new JsonResponse((object) $undo);
        } catch (ValidationException $e) {
            return ErrorResponse::make($e->getMessage(), $e->status, $e->errors());
        } catch (ReorderConflict $e) {
            return ErrorResponse::make($e->getMessage(), 409);
        }
    }

    /**
     * The `reorder` row of a saved move (the moved row's id; an undo is a move too) or list (no record key).
     */
    protected function logReorder(Grid $grid, Request $request, mixed $id): void
    {
        $logger = app(OperationLogger::class);
        $logger->guard(fn () => $logger->record('reorder', [
            'connection' => $grid->rows()->query()->getConnection(),
            ...$logger->routeContext($request->route() instanceof Route ? $request->route() : null),
            'record_key' => is_scalar($id) ? ($grid->rows()->normalizeId($id) ?? $id) : null,
        ]));
    }

    /**
     * An ErrorResponse: { message }.
     */
    protected function unavailable(): JsonResponse
    {
        return ErrorResponse::make(__('brume::grid.endpoint_unavailable'), 404);
    }
}
