<?php

namespace Brume\Grid\Actions;

use Brume\Grid\Grid;
use Brume\Grid\RowLookup;
use Brume\Http\ErrorResponse;
use Brume\OperationLog\OperationLogger;
use Brume\OperationLog\PasswordFields;
use Brume\Pages\ErrorPage;
use Brume\Permissions\Permissions;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Answers endpoints.action: an ActionRequest { target: row|batch|tool, ids } for the action keyed
 * $key, with an ActionResponse { feedback } or an ErrorResponse.
 *
 * The rows come from the grid's own query (the developer's conditions and global scopes, not the
 * list's search, filters or paging; see Grid::rows()), so an id the list could never show is refused
 * with 404, and a row the action's visible() refuses with 403, before anything runs. An action the
 * user lacks the permission for (its permission(), else delete / create / update) is refused with
 * 403 before the body is read. A batch takes at most the grid's largest page of ids. The action
 * runs in a database transaction on the model's connection. Once it has run, the operation log gets
 * a `delete` row with the rows really deleted (none: no row), or an `action` row with the action key
 * and its form input.
 */
class ActionRunner
{
    public function run(Grid $grid, Request $request, string $key): JsonResponse
    {
        $context = [
            'scope' => $key,
            'operation_id' => $request->attributes->get('brume.operation_id'),
        ];
        $event = $key === 'delete' ? 'delete' : 'action';
        $entered = false;
        try {
            $response = $this->perform($grid, $request, $key, $context, $event, $entered);
        } catch (\Throwable $error) {
            app(OperationLogger::class)->failed($event, $request, $entered, $context);
            throw $error;
        }
        if (! $response->isSuccessful()) {
            app(OperationLogger::class)->failed($event, $request, $entered, $context);
        }

        return $response;
    }

    private function perform(Grid $grid, Request $request, string $key, array &$context, string &$event, bool &$entered): JsonResponse
    {
        // An action key the grid does not have is a 404 whatever the body says, like an
        // endpoint the grid does not offer.
        $found = array_filter(array_map(fn (string $target) => $grid->findAction($target, $key), ['row', 'batch', 'tool']));
        if ($found === []) {
            return ErrorResponse::make(__('brume::grid.endpoint_unavailable'), 404);
        }

        // The action's own permission (R5): refused before the body is even read when no action
        // under this key is allowed, and again below for the one the target names.
        $permissions = app(Permissions::class);
        $user = $permissions->user();
        $route = $request->route() instanceof Route ? $request->route() : null;
        $allowed = fn (Action $action) => $permissions->permitsAction($user, $action, $route);
        if (array_filter($found, $allowed) === []) {
            return $this->forbidden();
        }

        try {
            $rows = $grid->rows();
            ['target' => $target, 'ids' => $ids] = $this->validated($request, $rows, $grid->maxBatchSize());

            $context['target'] = $target;
            $context['scope'] = [$rows->query()->getModel()->getTable(), $key];
            $action = $grid->findAction($target, $key);

            if ($action === null) {
                return ErrorResponse::make(__('brume::grid.endpoint_unavailable'), 404);
            }

            if (! $allowed($action)) {
                return $this->forbidden();
            }

            $models = $rows->find($ids);

            if ($models === null) {
                return ErrorResponse::make(__('brume::grid.action.not_found'), 404);
            }

            if ($models->contains(fn (Model $row) => ! $action->isVisibleFor($row))) {
                return ErrorResponse::make(__('brume::grid.action.forbidden'), 403);
            }

            $event = $action instanceof DeleteAction ? 'delete' : 'action';
            $context['record_key'] = $ids;
            $context['connection'] = $rows->query()->getConnection();
            $input = $action->validateInput($request, $rows->query()->getModel());

            $entered = true;
            $feedback = $rows->query()->getConnection()->transaction(fn () => $action->execute($models, $request, $input));
        } catch (ValidationException $e) {
            return ErrorResponse::make($e->getMessage(), $e->status, $e->errors());
        }

        app(OperationLogger::class)->guard(fn () => $this->log($action, $models, $input, $route, $rows, $context));

        $feedback ??= Feedback::toast('success', __('brume::grid.action.done', ['label' => $action->label()]))->refresh();

        // An object even when empty: a PHP [] would encode as a JSON list.
        return new JsonResponse(['feedback' => (object) $feedback->toArray()]);
    }

    /**
     * The operation log row of an action that ran, a cancelling feedback included.
     *
     * @param  Collection<int, Model>  $models
     */
    protected function log(Action $action, Collection $models, array $input, ?Route $route, RowLookup $rows, array $operation): void
    {
        $logger = app(OperationLogger::class);
        unset($operation['record_key']);
        $context = $operation + [
            'resource' => $logger->routeContext($route)['resource'],
            'permission' => $logger->requirementPermission(app(Permissions::class)->actionRequirement($action), $route),
        ];

        if ($action instanceof DeleteAction) {
            $deleted = $this->deletedKeys($models, $rows);
            if ($deleted !== []) {
                $logger->record('delete', $context + ['record_key' => $deleted]);
            }

            return;
        }

        // The input is the raw validated values, so a password field is masked here by its type (Masker only sees names).
        if ($input !== [] && ($form = $action->inputForm()) !== null) {
            $input = PasswordFields::mask($input, $form->fields());
        }

        $logger->record('action', $context + [
            'record_key' => $models->isEmpty() ? null : $models->map(fn (Model $model) => $model->getKey())->all(),
            'changes' => ['action' => $action->key()] + ($input !== [] ? ['input' => $input] : []),
        ]);
    }

    /**
     * The keys of $models whose row is now gone from the table or soft deleted, in their order. Read back from the
     * database rather than from each model's exists flag: a resource delete cancelled by a form hook rolls back the rows
     * it had already deleted.
     *
     * @param  Collection<int, Model>  $models
     * @return list<int|string>
     */
    protected function deletedKeys(Collection $models, RowLookup $rows): array
    {
        $keys = $models->map(fn (Model $row) => $row->getKey())->values()->all();
        if ($keys === []) {
            return [];
        }
        $model = $rows->query()->getModel();
        $remaining = $model->newQueryWithoutScopes()
            ->whereKey($keys)
            ->when(
                in_array(SoftDeletes::class, class_uses_recursive($model), true),
                fn ($query) => $query->whereNull($model->getQualifiedDeletedAtColumn()),
            )
            ->pluck($model->getKeyName())
            ->map(fn (mixed $key) => (string) $key)
            ->all();

        return array_values(array_filter($keys, fn (mixed $key) => ! in_array((string) $key, $remaining, true)));
    }

    /** The 403 brume.authorize answers, for an action the user may not run. */
    protected function forbidden(): JsonResponse
    {
        return ErrorResponse::make(ErrorPage::forbidden()->title(), 403);
    }

    /**
     * The ActionRequest, with each id normalized and once (see RowLookup::normalizeId(): "01" is 1
     * on an integer key): a row action takes one id, a batch action one to $max, a tool none.
     *
     * @return array{target: 'row'|'batch'|'tool', ids: list<int|string>}
     *
     * @throws ValidationException
     */
    protected function validated(Request $request, RowLookup $rows, int $max): array
    {
        $target = $request->input('target');

        $data = Validator::make($request->all(), [
            'target' => ['required', 'string', 'in:row,batch,tool'],
            'ids' => [
                'present', 'array', 'list',
                ...match ($target) {
                    'row' => ['size:1'],
                    'batch' => ['min:1', 'max:'.$max],
                    'tool' => ['max:0'],
                    default => [],
                },
            ],
            'ids.*' => [function (string $attribute, mixed $value, Closure $fail) use ($rows) {
                if ($rows->normalizeId($value) === null) {
                    $fail(__('brume::grid.invalid_id'));
                }
            }],
        ], $target === 'batch' ? ['ids.max' => __('brume::grid.action.too_many', ['max' => $max])] : [])->validate();

        $ids = array_map(fn (mixed $id) => $rows->normalizeId($id), $data['ids']);

        return ['target' => $data['target'], 'ids' => array_values(array_unique($ids))];
    }
}
