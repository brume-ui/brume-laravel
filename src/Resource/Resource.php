<?php

namespace Brume\Resource;

use Brume\Facades\Brume;
use Brume\Form\Drafts;
use Brume\Form\Form;
use Brume\Form\FormSaver;
use Brume\Form\JsonValues;
use Brume\Form\StepValidator;
use Brume\Grid\Actions\AddChildAction;
use Brume\Grid\Grid;
use Brume\Grid\RowLookup;
use Brume\Http\ErrorResponse;
use Brume\Options\OptionsController;
use Brume\Pages\ErrorPage;
use Brume\Permissions\Permissions;
use Brume\Uploads\UploadController;
use Brume\Widgets\Button;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;

abstract class Resource extends Controller
{
    protected string $model;

    protected string $name = '';

    protected bool $deletable = true;

    protected function query(): Builder
    {
        return $this->model::query();
    }

    abstract protected function grid(Grid $grid): void;

    abstract protected function form(Form $form): void;

    protected function quickCreate(Form $form): void {}

    /**
     * Whether records can be created here. When not, the list has no 新增, a save offers no 再新增, and the
     * create page, its form options and every save without a record (store, upload, step, draft) answer 404.
     */
    protected function creatable(): bool
    {
        return true;
    }

    final public function index(Request $request): Grid
    {
        $grid = Grid::make($this->query())->title($this->name);
        $this->grid($grid);
        if ($this instanceof HasDetail) {
            $grid->rowActions(Button::make(__('brume::grid.view'), fn (Model $record) => $this->url($request, 'show', $record->getKey())));
        }
        $form = $this->buildForm($request);
        $editable = $this->editableRows($request);
        // The {id} template gives every row an edit entry, so with a per-row rule only _meta.editUrl is sent.
        $grid->resource(['name' => $this->name] + ($this->creatable() ? ['createUrl' => $this->url($request, 'create')] : []) + ($editable === null ? ['editUrl' => $this->url($request, 'edit', '__BRUME_ID__')] : []) + ['presentation' => $form->resolvedPresentation()]);
        $grid->editUrl(fn (Model $record) => $editable === null || $editable($record) ? $this->url($request, 'edit', $record->getKey()) : null);
        $quick = Form::make($this->query());
        $this->quickCreate($quick);
        if ($this->creatable() && $quick->fields() !== []) {
            $grid->quickCreate(fn (Form $form) => $this->quickCreate($form->name($this->name)->urls(fn (Model $saved) => $this->saveUrls($request, $saved))));
        }
        if ($this->deletable) {
            $grid->deletable()->deleteUsing(fn (Model $record) => $this->buildForm($request, $record));
        }

        return $grid;
    }

    final public function create(Request $request)
    {
        if (! $this->creatable()) {
            return $this->notFound($request);
        }
        $form = $this->buildForm($request);
        $this->prefillParent($form, $request);

        return $this->withDraft($form, null)->toResponse($request);
    }

    /**
     * 新增子項 (Grid::treeView()) opens the create form with ?_brume_parent={id}: the field named
     * after the tree's parent column defaults to that row's key, when the row is in the list's
     * query and the form has such a field.
     */
    protected function prefillParent(Form $form, Request $request): void
    {
        $value = $request->query(AddChildAction::PARAMETER);

        if ($value === null) {
            return;
        }

        $grid = Grid::make($this->query());
        $this->grid($grid);
        if ($this instanceof HasDetail) {
            $grid->rowActions(Button::make(__('brume::grid.view'), fn (Model $record) => $this->url($request, 'show', $record->getKey())));
        }
        $column = $grid->treeParent();
        $rows = $grid->rows();
        $id = $rows->normalizeId($value);
        $form->initialize();
        $field = $column !== null ? ($form->fields()[$column] ?? null) : null;

        if ($field !== null && $id !== null && ($parent = $rows->find([$id])?->first()) !== null) {
            $field->default($parent->getKey());
        }
    }

    final public function edit(Request $request)
    {
        return match (true) {
            ($record = $this->record($request)) === null => $this->notFound($request),
            ! $this->mayEdit($request, $record) => $this->forbidden($request),
            default => $this->withDraft($this->buildForm($request, $record), $record)->toResponse($request),
        };
    }

    /** The signed-in user's draft of a step form, for its create or edit page. */
    private function withDraft(Form $form, ?Model $record): Form
    {
        if ($form->draftsEnabled()) {
            $form->initialize();
            $form->draft(Drafts::forPage($form, $record));
        }

        return $form;
    }

    final public function options(Request $request)
    {
        if (! $this->creatable()) {
            return $this->notFound($request);
        }

        return app(OptionsController::class)->respond($this->buildForm($request), $request);
    }

    final public function recordOptions(Request $request)
    {
        return match (true) {
            ($record = $this->record($request)) === null => $this->notFound($request),
            ! $this->mayEdit($request, $record) => $this->forbidden($request),
            default => app(OptionsController::class)->respond($this->buildForm($request, $record), $request),
        };
    }

    final public function store(Request $request)
    {
        if (! $this->creatable()) {
            return $this->notFound($request);
        }

        return $this->persist($request, null);
    }

    final public function update(Request $request)
    {
        return match (true) {
            ($record = $this->record($request)) === null => $this->notFound($request),
            ! $this->mayEdit($request, $record) => $this->forbidden($request),
            default => $this->persist($request, $record),
        };
    }

    /**
     * Which rows the signed-in admin may edit, on top of the route's update permission: null for
     * every row (the default), or fn (Model $record): bool. A row it refuses has no edit link, and
     * its edit form, form options, save and upload answer 403.
     *
     * Only those form endpoints. Row actions (delete included), editable cells and reordering do
     * not consult it: guard them yourself, e.g. with the same rule in Action::visible() (which
     * also answers 403), or leave them off the grid.
     */
    protected function editableRows(Request $request): ?Closure
    {
        return null;
    }

    final protected function mayEdit(Request $request, Model $record): bool
    {
        $editable = $this->editableRows($request);

        return $editable === null || (bool) $editable($record);
    }

    protected function persist(Request $request, ?Model $record)
    {
        $form = $this->buildForm($request, $record);
        try {
            if ($request->route()->getAction('brume_resource_upload')) {
                $form->initialize();

                return app(UploadController::class)->store($form, $request);
            }

            if ($request->route()->getAction('brume_resource_step')) {
                $form->initialize();
                StepValidator::validate($form, $this->stepValues($request), (string) $request->input('step'), $record);

                return response()->noContent();
            }

            if ($request->route()->getAction('brume_resource_draft')) {
                if (! $form->draftsEnabled()) {
                    return $this->notFound($request);
                }
                $form->initialize();
                if ($request->isMethod('DELETE')) {
                    Drafts::discard($form, $record);

                    return response()->noContent();
                }

                return response()->json(['savedAt' => Drafts::savedAt(Drafts::save($form, $record, $this->stepValues($request), (string) $request->input('step')))]);
            }

            $result = app(FormSaver::class)->save($form, $record, $request);
            if ($form->draftsEnabled() && ! isset($result['cancelled'])) {
                // The record is saved; a draft that cannot be deleted is reported, not turned into a failed save.
                rescue(fn () => Drafts::discard($form, $record));
            }

            return response()->json($result);
        } catch (ValidationException $e) {
            return ErrorResponse::make($e->getMessage(), $e->status, $e->errors());
        }
    }

    /** @return array<string, mixed> */
    private function stepValues(Request $request): array
    {
        $values = JsonValues::requestValue($request, 'values', []);
        $values = $values instanceof \stdClass ? get_object_vars($values) : $values;
        if (! is_array($values)) {
            throw ValidationException::withMessages(['values' => 'Values must be an object.']);
        }

        return $values;
    }

    protected function buildForm(Request $request, ?Model $record = null): Form
    {
        $form = Form::make($this->query())->id($request->route()->getAction(ResourceRouteRegistrar::ACTION_KEY))->name($this->name)->forRecord($record)
            ->submitTo($record === null ? 'post' : 'put', $this->url($request, $record === null ? 'store' : 'update', $record?->getKey()))
            ->optionsUrl($this->url($request, $record === null ? 'options' : 'record-options', $record?->getKey()))
            ->uploadUrl($this->url($request, $record === null ? 'upload' : 'record-upload', $record?->getKey()))
            ->listUrl($this->url($request, 'index'))
            ->urls(fn (Model $saved) => $this->saveUrls($request, $saved));
        $form->markResourceForm();
        $this->form($form);
        if ($form->hasSteps()) {
            $form->stepUrl($this->url($request, $record === null ? 'step' : 'record-step', $record?->getKey()));
        }
        if ($form->draftsEnabled()) {
            $form->draftUrl($this->url($request, $record === null ? 'draft-save' : 'record-draft-save', $record?->getKey()));
        }
        // 繼續編輯 needs update and 再新增 create, like the edit and create pages they open.
        $permissions = app(Permissions::class);
        $form->withoutAfter(array_keys(array_filter([
            'edit' => ! $permissions->shows(null, 'update', $request),
            'create' => ! $this->creatable() || ! $permissions->shows(null, 'create', $request),
        ])));

        return $form;
    }

    /**
     * The urls a save answers with. The create url needs create; the edit url is always sent,
     * because the v0 FormSubmitResponse requires it (without update the picker offers no 繼續編輯
     * and the edit page answers 403).
     *
     * @return array<string, string>
     */
    protected function saveUrls(Request $request, Model $saved): array
    {
        return ['list' => $this->url($request, 'index'), 'edit' => $this->url($request, 'edit', $saved->getKey())]
            + ($this->creatable() && app(Permissions::class)->shows(null, 'create', $request) ? ['create' => $this->url($request, 'create')] : []);
    }

    protected function url(Request $request, string $action, int|string|null $id = null): string
    {
        $url = route($request->route()->getAction(ResourceRouteRegistrar::ROUTE_NAMES)[$action], ['_brume_record' => $id, ...$request->route()->parameters()], false);

        return str_replace('__BRUME_ID__', '{id}', $url);
    }

    protected function record(Request $request): ?Model
    {
        ResourceRouteRegistrar::takeArgument($request->route(), $request);
        $lookup = new RowLookup($this->query());
        $id = $lookup->normalizeId($request->attributes->get(ResourceRouteRegistrar::RECORD));

        return $id === null ? null : $lookup->find([$id])?->first();
    }

    /** The 403 brume.authorize answers: the error page, or a JSON ErrorResponse to a form or JSON call. */
    protected function forbidden(Request $request)
    {
        $page = ErrorPage::forbidden();
        $response = $request->hasHeader('X-Brume-Form') || $request->expectsJson() || ResourceRouteRegistrar::isJsonEndpoint($request)
            ? ErrorResponse::make($page->title(), $page->status())
            : Brume::render($page)->toResponse($request)->setStatusCode($page->status());
        $response->setVary('X-Brume-Form', false);

        return $response;
    }

    protected function notFound(Request $request)
    {
        if ($request->hasHeader('X-Brume-Form') || $request->expectsJson() || ResourceRouteRegistrar::isJsonEndpoint($request)) {
            $response = ErrorResponse::make(__('brume::error.not_found.message'), 404);
        } else {
            $response = Brume::render(ErrorPage::notFound())->toResponse($request)->setStatusCode(404);
        }
        $response->setVary('X-Brume-Form', false);

        return $response;
    }
}
