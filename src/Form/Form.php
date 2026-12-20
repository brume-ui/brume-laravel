<?php

namespace Brume\Form;

use Brume\BrumeManager;
use Brume\Contracts\Renderable;
use Brume\Facades\Brume;
use Brume\Form\Fields\Field;
use Brume\Form\Fields\Upload;
use Brume\Options\OptionSource;
use Brume\Support\AppProfile;
use Brume\Support\Href;
use Brume\Widgets\Alert;
use Brume\Widgets\Callout;
use Brume\Widgets\Code;
use Brume\Widgets\Markdown;
use Brume\Widgets\Table;
use Closure;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use InvalidArgumentException;
use LogicException;

class Form implements Renderable, Responsable
{
    protected string $name = '';

    protected ?string $id = null;

    public function id(string $id): static
    {
        if (trim($id) === '') {
            throw new LogicException('Form identity must not be empty.');
        }
        $this->id = $id;

        return $this;
    }

    /** The id declared with id(), or null when the form falls back to its route name. */
    public function explicitId(): ?string
    {
        return $this->id;
    }

    public function formId(): string
    {
        return $this->id ?? throw new LogicException('Configure Form::id() with a stable identity before using uploads or editor images (or call withoutImages() on the editor).');
    }

    protected ?string $optionsUrl = null;

    public function optionsUrl(string $url): static
    {
        $this->optionsUrl = Href::checked($url, 'Form::optionsUrl');

        return $this;
    }

    protected ?string $uploadUrl = null;

    protected ?string $listUrl = null;

    public function uploadUrl(string $url): static
    {
        $this->uploadUrl = Href::checked($url, 'Form::uploadUrl');

        return $this;
    }

    protected ?string $stepUrl = null;

    public function stepUrl(string $url): static
    {
        $this->stepUrl = Href::checked($url, 'Form::stepUrl');

        return $this;
    }

    protected ?string $draftUrl = null;

    /** @var array<string, mixed>|null */
    protected ?array $draft = null;

    public function draftUrl(string $url): static
    {
        $this->draftUrl = Href::checked($url, 'Form::draftUrl');

        return $this;
    }

    /** @param  array<string, mixed>|null  $draft  the FormDraft wire shape (Drafts::forPage()), or null for none */
    public function draft(?array $draft): static
    {
        $this->draft = $draft;

        return $this;
    }

    public function listUrl(string $url): static
    {
        $this->listUrl = Href::checked($url, 'Form::listUrl');

        return $this;
    }

    public function toResponse($request)
    {
        $response = $request->hasHeader('X-Brume-Form')
            ? response()->json(['schemaVersion' => BrumeManager::SCHEMA_VERSION, 'page' => $this->toSchema($request)])
            : Brume::render($this)->toResponse($request);
        $response->setVary('X-Brume-Form', false);

        return $response;
    }

    protected ?string $title = null;

    protected ?string $description = null;

    protected string $layout = 'stacked';

    protected string $presentation = 'auto';

    protected string $size = 'auto';

    protected bool $tabs = false;

    protected ?Model $record = null;

    protected ?Closure $recordLabel = null;

    protected ?array $submit = null;

    /** Set by withoutSubmit(): render with no `submit`, so the page has no save button. */
    protected bool $withoutSubmit = false;

    /** @var list<Field|FormNode> */
    protected array $nodes = [];

    /** @var array<string, Field> */
    protected array $fields = [];

    protected ?self $root = null;

    protected string $prefix = '';

    protected string $context = 'root';

    /** A repeater or relation picker row: fields that only make sense on the form page are refused here. */
    protected bool $nested = false;

    protected int $sectionSequence = 0;

    protected int $fieldsetSequence = 0;

    /** Greater than zero while a when() branch is being declared. */
    protected int $branchDepth = 0;

    protected array $embeds = [];

    protected array $hooks = [];

    protected bool $initialized = false;

    /** Declarations before a model-aware lifecycle hook; never reuse stale hook additions. */
    protected ?array $initialDeclarations = null;

    private function declarationCopy(): array
    {
        $fields = array_map(fn ($field) => clone $field, $this->fields);
        $nodes = array_map(fn ($node) => $node instanceof Field ? $fields[$node->path()] : $node->mapFields(fn ($field) => $fields[$field->path()]), $this->nodes);
        $remap = fn ($source) => $fields[$source->path()];
        foreach ($fields as $field) {
            $field->remapCascades($remap);
        }
        foreach ($nodes as $node) {
            $node instanceof FormNode && $node->remapCascades($remap);
        }

        return [$fields, $nodes, $this->embeds, $this->sectionSequence, $this->fieldsetSequence];
    }

    public function __clone()
    {
        [$this->fields, $this->nodes, $this->embeds, $this->sectionSequence, $this->fieldsetSequence] = $this->declarationCopy();
    }

    protected ?Closure $urlResolver = null;

    protected ?Closure $viewResolver = null;

    protected array $afterOptions = ['list', 'edit', 'create'];

    protected string $afterDefault = 'list';

    protected bool $afterDeclared = false;

    /** @var list<string> after-save options left out for this user (see withoutAfter()) */
    protected array $afterHidden = [];

    public function creating(Closure $fn): static
    {
        $this->hooks['creating'] = $fn;

        return $this;
    }

    public function editing(Closure $fn): static
    {
        $this->hooks['editing'] = $fn;

        return $this;
    }

    public function submitted(Closure $fn): static
    {
        $this->hooks['submitted'] = $fn;

        return $this;
    }

    public function saving(Closure $fn): static
    {
        $this->hooks['saving'] = $fn;

        return $this;
    }

    public function saved(Closure $fn): static
    {
        $this->hooks['saved'] = $fn;

        return $this;
    }

    public function deleting(Closure $fn): static
    {
        $this->hooks['deleting'] = $fn;

        return $this;
    }

    public function deleted(Closure $fn): static
    {
        $this->hooks['deleted'] = $fn;

        return $this;
    }

    /** Only saving promises mutable values; other hooks retain their value-only contract. */
    public function fireSaving(Model $record, array &$values): mixed
    {
        return isset($this->hooks['saving']) ? ($this->hooks['saving'])($record, $values) : null;
    }

    public function fire(string $event, mixed ...$arguments): mixed
    {
        return isset($this->hooks[$event]) ? ($this->hooks[$event])(...$arguments) : null;
    }

    public function urls(Closure $fn): static
    {
        $this->urlResolver = $fn;

        return $this;
    }

    public function viewUrl(Closure $fn): static
    {
        $this->viewResolver = $fn;

        return $this;
    }

    public function after(array $options = ['list', 'edit', 'create'], string $default = 'list'): static
    {
        foreach ($options as $option) {
            $this->choice($option, ['list', 'edit', 'create', 'view']);
        }
        if ($options === [] || ! in_array($default, $options, true)) {
            throw new InvalidArgumentException('After-save default must be an available option.');
        }
        $this->afterOptions = array_values(array_unique($options));
        $this->afterDefault = $default;
        $this->afterDeclared = true;

        return $this;
    }

    /** Whether after() was called explicitly (an embedded form only follows the after() default then; it shows no picker). */
    public function afterDeclared(): bool
    {
        return $this->afterDeclared;
    }

    /**
     * Leaves $options out of the after-save picker (a Resource drops edit without update and create
     * without create). When that leaves nothing, 返回列表 remains.
     *
     * @internal
     *
     * @param  list<string>  $options
     */
    public function withoutAfter(array $options): static
    {
        $this->afterHidden = array_values(array_unique([...$this->afterHidden, ...$options]));

        return $this;
    }

    public function afterSchema(): array
    {
        $options = array_values(array_filter($this->afterOptions, fn ($option) => ($option !== 'view' || $this->viewResolver !== null) && ! in_array($option, $this->afterHidden, true)));
        if ($options === [] && $this->afterHidden !== []) {
            $options = ['list'];
        }
        if ($options === []) {
            throw new LogicException('After-save options require a view URL.');
        }

        return ['options' => $options, 'default' => in_array($this->afterDefault, $options, true) ? $this->afterDefault : $options[0]];
    }

    public function saveUrls(Model $record): array
    {
        return AfterSave::urls($this->urlResolver ? ($this->urlResolver)($record) : [], $this->viewResolver ? ($this->viewResolver)($record) : null);
    }

    public function assertSaveUrls(): void
    {
        if ($this->urlResolver === null) {
            throw new LogicException('Configure Form::urls() with an edit URL before saving.');
        }
    }

    /** Re-run model-aware declarations only after the caller has locked/refreshed the root. */
    public function initializeForSave(): void
    {
        if ($this->record !== null) {
            $this->initialized = false;
        }
        $this->initialize();
    }

    public function initialize(): void
    {
        if ($this->initialized) {
            return;
        }
        if ($this->initialDeclarations !== null) {
            [$this->fields, $this->nodes, $this->embeds, $this->sectionSequence, $this->fieldsetSequence] = $this->initialDeclarations;
        }
        if (isset($this->hooks[$this->record === null ? 'creating' : 'editing'])) {
            $this->initialDeclarations = $this->declarationCopy();
        }
        $this->initialized = true;
        if ($this->record === null) {
            $this->fire('creating', $this);
        } else {
            $this->fire('editing', $this->record, $this);
        }
        if ($this->optionsUrl !== null) {
            $registry = new DeclarationRegistry($this->fields(), $this->record ?? $this->query->getModel());
            foreach ($registry->entries as $path => $entry) {
                if (method_exists($entry['field'], 'optionSource') && $entry['field']->optionSource() !== null) {
                    $entry['field']->optionsEndpoint($this->optionsUrl.(str_contains($this->optionsUrl, '?') ? '&' : '?').'field='.rawurlencode($path));
                }
            }
        }
    }

    public function formName(): string
    {
        return $this->name;
    }

    final public function __construct(protected Builder $query) {}

    public static function make(string|Builder $modelOrQuery): static
    {
        return new static(is_string($modelOrQuery) ? $modelOrQuery::query() : $modelOrQuery);
    }

    public function name(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    public function title(string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function description(string $text): static
    {
        $this->description = $text;

        return $this;
    }

    public function tabs(): static
    {
        if ($this->steps) {
            throw new LogicException($this->stepsLabel().'不能同時使用 steps() 與 tabs()：分步表單與分頁表單只能擇一。');
        }
        $this->tabs = true;

        return $this;
    }

    protected bool $steps = false;

    protected bool $drafts = true;

    protected bool $resourceForm = false;

    /**
     * 分步表單: every top-level section is one step (a section's showWhen hides the step and all its fields).
     * Only the new/edit form of a resource can be one; drafts (saved per user) are on unless turned off.
     */
    public function steps(bool $drafts = true): static
    {
        if ($this->tabs) {
            throw new LogicException($this->stepsLabel().'不能同時使用 steps() 與 tabs()：分步表單與分頁表單只能擇一。');
        }
        if (! $this->resourceForm) {
            throw new LogicException($this->stepsLabel().'不能使用 steps()：只有資源的新增與編輯表單才能分步，頁面表單、快速新增與動作表單都不行。');
        }
        if ($this->presentation === 'modal') {
            throw new LogicException($this->stepsLabel().'不能同時使用 steps() 與 presentation(\'modal\')：分步表單一律以整頁呈現。');
        }
        $this->steps = true;
        $this->drafts = $drafts;

        return $this;
    }

    /** @internal Called by Resource::buildForm(): only a resource's new/edit form may declare steps(). */
    public function markResourceForm(): static
    {
        $this->resourceForm = true;

        return $this;
    }

    public function hasSteps(): bool
    {
        return $this->steps;
    }

    public function draftsEnabled(): bool
    {
        return $this->steps && $this->drafts;
    }

    /** @return list<string> the top-level section keys, in order. */
    public function stepKeys(): array
    {
        $this->initialize();

        return array_map(fn (FormNode $node) => $node->attribute('key'), $this->stepNodes());
    }

    /** @return list<string> the root field paths declared inside the step (empty for an unknown step). */
    public function stepFields(string $step): array
    {
        $this->initialize();
        $node = $this->stepNode($step);
        $paths = [];
        $collect = function (array $children) use (&$collect, &$paths): void {
            foreach ($children as $child) {
                $child instanceof Field ? $paths[] = $child->path() : $collect($child->children());
            }
        };
        $collect($node?->children() ?? []);

        return array_values(array_intersect(array_keys($this->fields()), $paths));
    }

    /** Whether the step's section condition holds for these values; an unknown step is never visible. */
    public function stepVisible(string $step, array $values): bool
    {
        $this->initialize();
        $node = $this->stepNode($step);
        if ($node === null) {
            return false;
        }
        $condition = $node->attribute('showWhen');
        if ($condition === null) {
            return true;
        }
        $definitions = [];
        foreach ($this->fields() as $path => $field) {
            $definitions[$path] = ['type' => $field->type()] + $field->settings();
        }

        return Conditions::fromArray($condition)->evaluate($values, null, $definitions);
    }

    private function stepNode(string $step): ?FormNode
    {
        foreach ($this->stepNodes() as $node) {
            if ($node->attribute('key') === $step) {
                return $node;
            }
        }

        return null;
    }

    /** @return list<FormNode> */
    private function stepNodes(): array
    {
        foreach ($this->nodes as $node) {
            if (! $node instanceof FormNode || $node->type !== 'section') {
                throw new LogicException($this->stepsLabel().'的 steps() 只能放 section()：最外層不能有其他欄位或元件，請把它們放進某一個步驟。');
            }
        }

        return $this->nodes;
    }

    private function stepsLabel(): string
    {
        return '表單「'.($this->name !== '' ? $this->name : ($this->id ?? '未命名')).'」';
    }

    public function recordLabel(Closure $fn): static
    {
        $this->recordLabel = $fn;

        return $this;
    }

    public function forRecord(?Model $record): static
    {
        if ($this->record !== $record) {
            $this->initialized = false;
        }
        $this->record = $record;

        return $this;
    }

    public function record(): ?Model
    {
        return $this->record;
    }

    public function query(): Builder
    {
        return $this->query;
    }

    public function fields(): array
    {
        $claimed = [];
        foreach ($this->fields as $field) {
            if ($field->type() === 'display' || ($field->settings()['displayOnly'] ?? false)) {
                continue;
            }
            foreach ($field->mappedAttributes() ?: [$field->attributeName()] as $attribute) {
                foreach ($claimed as $existing) {
                    if (($field->mappedAttributes() !== [] || $existing['mapped']) && ($attribute === $existing['attribute'] || str_starts_with($attribute, $existing['attribute'].'.') || str_starts_with($existing['attribute'], $attribute.'.'))) {
                        throw new InvalidArgumentException('Conflicting mapped attribute: '.$attribute);
                    }
                }
                $claimed[] = ['attribute' => $attribute, 'mapped' => $field->mappedAttributes() !== []];
            }
        }

        return array_filter($this->fields, fn (Field $field) => ! $field instanceof Fields\Captcha);
    }

    /** The one captcha of this form page. It is never one of fields(): its answer is checked, then dropped. */
    public function captchaField(): ?Fields\Captcha
    {
        foreach ($this->fields as $field) {
            if ($field instanceof Fields\Captcha) {
                return $field;
            }
        }

        return null;
    }

    public function layout(string $layout): static
    {
        $this->layout = $this->choice($layout, ['stacked', 'horizontal']);

        return $this;
    }

    public function presentation(string $presentation): static
    {
        $presentation = $this->choice($presentation, ['auto', 'modal', 'page']);
        if ($this->steps && $presentation === 'modal') {
            throw new LogicException($this->stepsLabel().'不能同時使用 steps() 與 presentation(\'modal\')：分步表單一律以整頁呈現。');
        }
        $this->presentation = $presentation;

        return $this;
    }

    public function size(string $size): static
    {
        $this->size = $this->choice($size, ['auto', 'sm', 'md', 'lg']);

        return $this;
    }

    protected function choice(string $value, array $choices): string
    {
        if (! in_array($value, $choices, true)) {
            throw new InvalidArgumentException('Invalid form setting: '.$value);
        }

        return $value;
    }

    public function submitTo(string $method, string $url): static
    {
        $method = $this->choice(strtolower($method), ['post', 'put']);
        $safe = Href::checked($url, 'Form::submitTo');
        if ($safe === null) {
            throw new InvalidArgumentException('Unsafe form submit URL.');
        }
        $this->submit = ['method' => $method, 'url' => $safe, 'label' => __('brume::form.save')];
        $this->withoutSubmit = false;

        return $this;
    }

    /**
     * Renders the form with no `submit`: no save button, no 儲存後 picker, no Ctrl+Enter. For a page the user may only
     * view (mark its fields readOnly() too). Explicit on purpose: a form that merely forgot submitTo() still throws.
     */
    public function withoutSubmit(): static
    {
        $this->submit = null;
        $this->withoutSubmit = true;

        return $this;
    }

    protected function add(Field $field): Field
    {
        if ($this->context === 'columns') {
            throw new InvalidArgumentException('Use column() inside columns().');
        }
        $field->inContainer($this->prefix);
        $root = $this->root ?? $this;
        foreach (array_keys($root->embeds) as $path) {
            if ($path === $field->path() || str_starts_with($path, $field->path().'.')) {
                throw new InvalidArgumentException('Conflicting embeds path: '.$field->path());
            }
        }
        foreach ($root->fields as $path => $existing) {
            if ($root->branchDepth > 0 && $path === $field->path()) {
                throw new InvalidArgumentException('Field "'.$field->path().'" is already declared. A when() branch cannot declare a name that exists elsewhere in the form; declare the field once and share it between branches with showWhen(Conditions::in(...)).');
            }
            if ($path === $field->path() || str_starts_with($path, $field->path().'.') || str_starts_with($field->path(), $path.'.')) {
                throw new InvalidArgumentException('Duplicate or conflicting form field path: '.$field->path());
            }
        }
        $root->fields[$field->path()] = $field;
        $this->nodes[] = $field;
        if (method_exists($field, 'bindCascade')) {
            $field->bindCascade($this);
        }

        return $field;
    }

    public function repeater(string $name, string $label, Closure $fields): Fields\Repeater
    {
        $row = new static($this->query);
        $row->nested = true;
        $fields($row);
        $row->assertReservedFields(['_brume']);

        return $this->add(new Fields\Repeater($name, $label, $row));
    }

    /** Alias of repeater(): rows of sub-fields stored as JSON. */
    public function array(string $name, string $label, Closure $fields): Fields\Repeater
    {
        return $this->repeater($name, $label, $fields);
    }

    /** A JSON repeater shown as a table (stacked cards on narrow screens). */
    public function table(string $name, string $label, Closure $fields): Fields\Repeater
    {
        return $this->repeater($name, $label, $fields)->table();
    }

    public function keyValue(string $name, string $label): Fields\KeyValue
    {
        return $this->add(new Fields\KeyValue($name, $label));
    }

    public function list(string $name, string $label): Fields\ListField
    {
        return $this->add(new Fields\ListField($name, $label));
    }

    public function listbox(string $name, string $label): Fields\Listbox
    {
        return $this->add(new Fields\Listbox($name, $label));
    }

    public function autocomplete(string $name, string $label): Fields\Autocomplete
    {
        return $this->add(new Fields\Autocomplete($name, $label));
    }

    public function tree(string $name, string $label): Fields\Tree
    {
        return $this->add(new Fields\Tree($name, $label));
    }

    /** The nodes declared directly in this form, in order. */
    public function directNodes(): array
    {
        return $this->nodes;
    }

    public function relationPicker(string $name, string $label, OptionSource $source): Fields\RelationPicker
    {
        $row = new static($this->query);
        $row->nested = true;

        return $this->add(new Fields\RelationPicker($name, $label, $source, $row));
    }

    public function assertReservedFields(array $reserved): void
    {
        foreach (array_keys($this->fields) as $path) {
            if (in_array(explode('.', $path)[0], $reserved, true)) {
                throw new InvalidArgumentException('Reserved row field: '.$path);
            }
        }
    }

    public function nodesSchema(?Model $record = null, ?Model $root = null): array
    {
        return FormNode::schemas($this->nodes, $record, $root);
    }

    public function valuesFor(?Model $record): array
    {
        $values = [];
        foreach ($this->fields() as $path => $field) {
            data_set($values, $path, $field->valueFor($record));
        }

        return $values;
    }

    public function component(string $name, string $label, string $component, array $props = []): Fields\CustomField
    {
        return $this->add(new Fields\CustomField($name, $label, $component, $props));
    }

    public function text(string $name, ?string $label = null): Fields\Text
    {
        return $this->add(new Fields\Text($name, $label));
    }

    public function textarea(string $name, ?string $label = null): Fields\Textarea
    {
        return $this->add(new Fields\Textarea($name, $label));
    }

    /** Rich text (HTML) editor; values are sanitised on save and before they reach the browser. */
    public function editor(string $name, ?string $label = null): Fields\RichText
    {
        return $this->add(new Fields\RichText($name, $label));
    }

    /** Markdown source editor; the text is stored as is (line endings normalised), never rendered by the server. */
    public function markdown(string $name, ?string $label = null): Fields\Markdown
    {
        return $this->add(new Fields\Markdown($name, $label));
    }

    public function email(string $name, ?string $label = null): Fields\Email
    {
        return $this->add(new Fields\Email($name, $label));
    }

    public function url(string $name, ?string $label = null): Fields\Url
    {
        return $this->add(new Fields\Url($name, $label));
    }

    public function mobile(string $name, ?string $label = null): Fields\Mobile
    {
        return $this->add(new Fields\Mobile($name, $label));
    }

    public function color(string $name, ?string $label = null): Fields\Color
    {
        return $this->add(new Fields\Color($name, $label));
    }

    public function tel(string $name, ?string $label = null): Fields\Tel
    {
        return $this->add(new Fields\Tel($name, $label));
    }

    public function ip(string $name, ?string $label = null): Fields\Ip
    {
        return $this->add(new Fields\Ip($name, $label));
    }

    public function rate(string $name, ?string $label = null): Fields\Rate
    {
        return $this->add(new Fields\Rate($name, $label));
    }

    public function slider(string $name, ?string $label = null): Fields\Slider
    {
        return $this->add(new Fields\Slider($name, $label));
    }

    public function icon(string $name, ?string $label = null): Fields\Icon
    {
        return $this->add(new Fields\Icon($name, $label));
    }

    public function time(string $name, ?string $label = null): Fields\Time
    {
        return $this->add(new Fields\Time($name, $label));
    }

    /** A read-only record id, shown on edit and left out of the schema while the record is new. */
    public function idField(string $name = 'id', ?string $label = 'ID'): Fields\Display
    {
        return $this->add(new Fields\IdField($name, $label));
    }

    /** Options 1-12 with month names; the stored value is the integer (Dcat keeps a padded string: use saveUsing() for that). */
    public function month(string $name, ?string $label = null): Fields\Select
    {
        return $this->add(new Fields\Month($name, $label));
    }

    /** An integer year, 1900-2100 unless min()/max() say otherwise. The number input never groups digits. */
    public function year(string $name, ?string $label = null): Fields\Number
    {
        return $this->add((new Fields\Number($name, $label))->min(1900)->max(2100));
    }

    public function timezone(string $name, ?string $label = null): Fields\Select
    {
        return $this->add(new Fields\Timezone($name, $label));
    }

    /** The form page's captcha: image from mews/captcha, answer checked then discarded before anything is saved. */
    public function captcha(?string $label = null): Fields\Captcha
    {
        if (! Fields\Captcha::installed()) {
            throw new LogicException('captcha() needs the mews/captcha package, installed with its service provider registered (package discovery): composer require mews/captcha (it also needs the GD extension).');
        }
        $root = $this->root ?? $this;
        if ($root->nested || $this->prefix !== '') {
            throw new InvalidArgumentException('A captcha belongs to the form page, not to a repeater row, relation picker or embeds.');
        }

        return $this->add(new Fields\Captcha($label));
    }

    public function password(string $name, ?string $label = null): Fields\Password
    {
        return $this->add(new Fields\Password($name, $label));
    }

    public function hidden(string $name, ?string $label = null): Fields\Hidden
    {
        return $this->add(new Fields\Hidden($name, $label));
    }

    public function display(string $name, ?string $label = null): Fields\Display
    {
        return $this->add(new Fields\Display($name, $label));
    }

    public function number(string $name, ?string $label = null): Fields\Number
    {
        return $this->add(new Fields\Number($name, $label));
    }

    public function decimal(string $name, ?string $label = null): Fields\Decimal
    {
        return $this->add(new Fields\Decimal($name, $label));
    }

    public function currency(string $name, ?string $label = null): Fields\Currency
    {
        return $this->add(new Fields\Currency($name, $label));
    }

    public function date(string $name, ?string $label = null): Fields\Date
    {
        return $this->add(new Fields\Date($name, $label));
    }

    public function datetime(string $name, ?string $label = null): Fields\Datetime
    {
        return $this->add(new Fields\Datetime($name, $label));
    }

    public function select(string $name, ?string $label = null): Fields\Select
    {
        return $this->add(new Fields\Select($name, $label));
    }

    public function multipleSelect(string $name, ?string $label = null): Fields\MultipleSelect
    {
        return $this->add(new Fields\MultipleSelect($name, $label));
    }

    public function radio(string $name, ?string $label = null): Fields\Radio
    {
        return $this->add(new Fields\Radio($name, $label));
    }

    public function checkbox(string $name, ?string $label = null): Fields\Checkbox
    {
        return $this->add(new Fields\Checkbox($name, $label));
    }

    public function switch(string $name, ?string $label = null): Fields\SwitchField
    {
        return $this->add(new Fields\SwitchField($name, $label));
    }

    /** The permission matrix: a list of permission names, drawn from Brume::permissions() (see Fields\Permissions). */
    public function permissions(string $name, string $label): Fields\Permissions
    {
        return $this->add(new Fields\Permissions($name, $label));
    }

    public function tags(string $name, ?string $label = null): Fields\Tags
    {
        return $this->add(new Fields\Tags($name, $label));
    }

    public function dateRange(string $name, string $label, string $startColumn, string $endColumn): Fields\DateRange
    {
        return $this->add(new Fields\DateRange($name, $label, $startColumn, $endColumn));
    }

    public function datetimeRange(string $name, string $label, string $startColumn, string $endColumn): Fields\DatetimeRange
    {
        return $this->add(new Fields\DatetimeRange($name, $label, $startColumn, $endColumn));
    }

    public function range(string $name, string $label, string $startColumn, string $endColumn): Fields\Range
    {
        return $this->add(new Fields\Range($name, $label, $startColumn, $endColumn));
    }

    public function map(string $name, string $label, string $latColumn, string $lngColumn): Fields\Map
    {
        return $this->add(new Fields\Map($name, $label, $latColumn, $lngColumn));
    }

    public function timeRange(string $name, string $label, string $startColumn, string $endColumn): Fields\TimeRange
    {
        return $this->add(new Fields\TimeRange($name, $label, $startColumn, $endColumn));
    }

    public function image(string $name, ?string $label = null): Upload
    {
        return $this->add(new Upload($name, $label, 'image', false));
    }

    public function multipleImage(string $name, ?string $label = null): Upload
    {
        return $this->add(new Upload($name, $label, 'image', true));
    }

    public function file(string $name, ?string $label = null): Upload
    {
        return $this->add(new Upload($name, $label, 'file', false));
    }

    public function multipleFile(string $name, ?string $label = null): Upload
    {
        return $this->add(new Upload($name, $label, 'file', true));
    }

    /** Capture a nested DSL scope, retaining one registry for complete value paths. */
    protected function capture(Closure $fields, string $context, ?string $prefix = null): array
    {
        if (in_array($this->context, ['row', 'columns'], true) && ! ($this->context === 'columns' && $context === 'column')) {
            throw new InvalidArgumentException('Invalid nested form structure in '.$this->context);
        }
        $child = new static($this->query);
        $child->root = $this->root ?? $this;
        $child->prefix = $prefix ?? $this->prefix;
        $child->context = $context;
        $before = $child->root->fields;
        $beforeEmbeds = $child->root->embeds;
        try {
            $fields($child);
        } catch (\Throwable $e) {
            $child->root->fields = $before;
            $child->root->embeds = $beforeEmbeds;
            throw $e;
        }

        return $child->nodes;
    }

    /** With $showWhen the section (a step, in a steps() form) and every root field in it show only when it holds. */
    public function section(string $title, Closure $fields, ?string $description = null, ?Conditions $showWhen = null): static
    {
        $children = $this->capture($fields, 'section');
        if ($showWhen !== null) {
            $apply = function (array $nodes) use (&$apply, $showWhen): void {
                foreach ($nodes as $node) {
                    $node instanceof Field ? $node->gatedBy($showWhen) : $apply($node->children());
                }
            };
            $apply($children);
        }
        $root = $this->root ?? $this;
        $this->nodes[] = new FormNode('section', ['key' => 'section-'.++$root->sectionSequence, 'title' => $title] + ($description !== null ? ['description' => $description] : []) + ($showWhen !== null ? ['showWhen' => $showWhen->jsonSerialize()] : []), $children);

        return $this;
    }

    /** A collapsible group of fields; layout only, so field paths stay as declared. */
    public function fieldset(string $title, Closure $fields): FieldsetNode
    {
        $children = $this->capture($fields, 'fieldset');
        $root = $this->root ?? $this;

        return $this->nodes[] = new FieldsetNode('fieldset-'.++$root->fieldsetSequence, $title, $children);
    }

    /** A repeater or relation row, where a when() condition is judged against the row. */
    public function isRowScope(): bool
    {
        return ($this->root ?? $this)->nested;
    }

    /**
     * Declare a when() branch in this scope: every field gets the condition, and the nodes are
     * wrapped in one group (except directly in a row, which only holds fields).
     *
     * @internal Called by the field's when().
     */
    public function cascade(Field $source, Conditions $condition, Closure $fields): void
    {
        $root = $this->root ?? $this;
        $before = count($this->nodes);
        $saved = [$root->fields, $root->embeds, $root->sectionSequence, $root->fieldsetSequence];
        $root->branchDepth++;
        try {
            $fields($this);
            $added = array_slice($this->nodes, $before);
            if ($added !== [] && $this->context !== 'row') {
                $group = new FormNode('group', [], $added);
                $group->cascade($source, $condition);
                $added = [$group];
            } else {
                foreach ($added as $node) {
                    $node instanceof Field ? $node->addCascade($source, $condition) : $node->cascade($source, $condition);
                }
            }
            $this->nodes = [...array_slice($this->nodes, 0, $before), ...$added];
        } catch (\Throwable $e) {
            [$root->fields, $root->embeds, $root->sectionSequence, $root->fieldsetSequence] = $saved;
            $this->nodes = array_slice($this->nodes, 0, $before);
            throw $e;
        } finally {
            $root->branchDepth--;
        }
    }

    /** Table rows hold plain field columns only; the groups of a when() branch are dropped there. */
    public function flattenGroups(): void
    {
        $this->nodes = FormNode::withoutGroups($this->nodes);
    }

    public function row(Closure $fields): static
    {
        $this->nodes[] = new FormNode('row', [], $this->capture($fields, 'row'));

        return $this;
    }

    public function columns(Closure $columns): static
    {
        $this->nodes[] = new FormNode('columns', [], $this->capture($columns, 'columns'));

        return $this;
    }

    public function column(int $width, Closure $fields): static
    {
        if ($this->context !== 'columns' || $width < 1 || $width > 12) {
            throw new InvalidArgumentException('column() requires columns() and a width from 1 to 12.');
        }
        $this->nodes[] = new FormNode('column', ['width' => $width], $this->capture($fields, 'column'));

        return $this;
    }

    public function block(?string $title, Closure $fields): static
    {
        $this->nodes[] = new FormNode('block', $title !== null ? ['title' => $title] : [], $this->capture($fields, 'block'));

        return $this;
    }

    public function divider(?string $label = null): static
    {
        if (in_array($this->context, ['row', 'columns'], true)) {
            throw new InvalidArgumentException('Divider cannot be used here.');
        }
        $this->nodes[] = new FormNode('divider', $label !== null ? ['label' => $label] : []);

        return $this;
    }

    /** A read-only block of rich copy. The frontend whitelist is authoritative; nothing is sanitised here. */
    public function html(string|Htmlable|Closure $html, ?string $label = null): static
    {
        if (in_array($this->context, ['row', 'columns'], true)) {
            throw new InvalidArgumentException('Html block cannot be used here.');
        }
        $this->nodes[] = new FormNode('html', ['html' => $html] + ($label !== null ? ['label' => $label] : []));

        return $this;
    }

    /**
     * A read-only notice, note or table (Alert, Callout, Markdown, Code, Table) at this point of the layout.
     * Like html() it goes anywhere a node may go except directly in a row or columns.
     */
    public function widget(Alert|Callout|Markdown|Code|Table $widget): static
    {
        if (in_array($this->context, ['row', 'columns'], true)) {
            throw new InvalidArgumentException('表單的 widget() 不能放在 row 或 columns 裡（那裡只收欄位）；請放在 section、block、fieldset 或表單最外層。');
        }
        $this->nodes[] = new WidgetNode($widget);

        return $this;
    }

    /**
     * A link styled as a button; $url is a string or Closure(?Model $record): string, checked when the page renders.
     * A literal URL that fails the rule throws InvalidArgumentException; a closure result that fails it (or is
     * null, empty or not a string) leaves the button out of the page and is reported instead, so data cannot 500 the form.
     */
    public function button(string $label, string|Closure $url): ButtonNode
    {
        if (in_array($this->context, ['row', 'columns'], true)) {
            throw new InvalidArgumentException('Button cannot be used here.');
        }

        return $this->nodes[] = new ButtonNode($label, $url);
    }

    public function embeds(string $name, string $label, Closure $fields): static
    {
        Field::assertPath($name);
        $path = $this->prefix.$name;
        $root = $this->root ?? $this;
        foreach (array_keys($root->fields) as $fieldPath) {
            if ($fieldPath === $path || str_starts_with($path, $fieldPath.'.')) {
                throw new InvalidArgumentException('Conflicting embeds path: '.$path);
            }
        }
        if (isset($root->embeds[$path])) {
            throw new InvalidArgumentException('Duplicate embeds path: '.$path);
        }
        $children = $this->capture($fields, 'embeds', $path.'.');
        $root->embeds[$path] = true;
        $this->nodes[] = new FormNode('embeds', ['name' => $name, 'label' => $label], $children);

        return $this;
    }

    /** For upload.extra: structures, dotted names and further uploads are not supported. */
    public function plainFields(): array
    {
        foreach ($this->nodes as $node) {
            if (! $node instanceof Field || ! in_array($node->type(), ['text', 'textarea', 'email', 'url', 'mobile', 'password', 'hidden', 'display', 'number', 'decimal', 'currency', 'date', 'datetime', 'dateRange', 'datetimeRange', 'select', 'multipleSelect', 'radio', 'checkbox', 'switch', 'tags', 'color', 'tel', 'ip', 'rate', 'slider', 'icon', 'time', 'range', 'timeRange', 'autocomplete'], true) || $node instanceof Fields\Listbox || (method_exists($node, 'optionSource') && $node->optionSource() !== null) || isset($node->settings()['excludeSelectedIn']) || str_contains($node->name(), '.')) {
                throw new InvalidArgumentException('Upload extras must be flat non-upload fields.');
            }
        }

        return $this->nodes;
    }

    public function toSchema(Request $request): array
    {
        if ($this->submit === null && ! $this->withoutSubmit) {
            throw new LogicException('Configure Form::submitTo() before rendering.');
        }
        $this->initialize();
        new DeclarationRegistry($this->fields(), $this->record ?? $this->query->getModel());
        $snapshot = new FormSnapshot;
        $values = $snapshot->values($this, $this->record, root: $this->record);
        foreach (array_keys($this->embeds) as $path) {
            // Only declared object containers are cast; list-valued fields keep their arrays.
            data_set($values, $path, (object) (data_get($values, $path) ?? []));
        }
        $count = count($this->fields);
        $long = count(array_filter($this->fields, fn ($field) => $field->isLong())) > 0 || $this->hasEmbeds();
        $presentation = $this->resolvedPresentation();
        $size = $this->size === 'auto' ? ($this->layout === 'horizontal' || $count > 8 ? 'lg' : ($count <= 3 && ! $long ? 'sm' : 'md')) : $this->size;
        $page = [
            'type' => 'form', 'title' => $this->title ?? __($this->record === null ? 'brume::form.create_title' : 'brume::form.edit_title', ['name' => $this->name]),
            'formId' => AppProfile::rendererId($this->id ?? ($this->needsStableId($this->fields, true) ? $this->formId() : ($request->route()?->getName() ?? $request->path()))), 'name' => $this->name, 'mode' => $this->record === null ? 'create' : 'edit',
            'form' => ['layout' => $this->layout, 'nodes' => $this->nodesSchema($this->record, $this->record)] + ($this->steps ? ['sections' => 'steps', 'drafts' => $this->drafts] : ($this->tabs ? ['sections' => 'tabs'] : [])),
            'values' => array_is_list($values) ? (object) $values : $values,
            ...($this->submit !== null ? ['submit' => $this->submit] : []), 'after' => $this->afterSchema(), 'presentation' => $presentation, 'size' => $size,
        ];
        if ($snapshot->rowFields !== []) {
            $page['form']['rowFields'] = $snapshot->rowFields;
        }
        if ($this->description !== null) {
            $page['description'] = $this->description;
        }
        if ($this->record !== null) {
            $page['record'] = ['id' => $this->record->getKey()];
            if ($this->recordLabel !== null) {
                $page['record']['label'] = (string) ($this->recordLabel)($this->record);
            }
        }

        if ($this->uploadUrl !== null) {
            $page['uploadUrl'] = $this->uploadUrl;
        }
        if ($this->listUrl !== null) {
            $page['listUrl'] = $this->listUrl;
        }
        if ($this->steps && $this->stepUrl !== null) {
            $page['stepUrl'] = $this->stepUrl;
        }
        if ($this->draftsEnabled() && $this->draftUrl !== null) {
            $page['draftUrl'] = $this->draftUrl;
            $page['draft'] = $this->draft;
        }

        return $page;
    }

    /** Structural list metadata; does not initialize the form lifecycle or read model values. */
    public function resolvedPresentation(): string
    {
        if ($this->steps) {
            $this->stepNodes();

            return 'page';
        }
        $sections = count(array_filter($this->nodes, fn ($node) => $node instanceof FormNode && $node->type === 'section'));

        return $this->presentation === 'auto' ? ($sections >= 3 || count($this->fields) > 16 ? 'page' : 'modal') : $this->presentation;
    }

    /** Root uploads and any rich text or Markdown editor that uploads images (at any depth) need Form::id(). */
    private function needsStableId(array $fields, bool $root): bool
    {
        foreach ($fields as $field) {
            if (($root && $field instanceof Upload) || ($field instanceof Fields\AcceptsImages && $field->imagesEnabled())) {
                return true;
            }
            if (($field instanceof Fields\Repeater || $field instanceof Fields\RelationPicker) && $this->needsStableId($field->rowForm()->fields(), false)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @internal The paths of the form's embeds() objects.
     *
     * @return list<string>
     */
    public function embedsPaths(): array
    {
        return array_keys($this->embeds);
    }

    protected function hasEmbeds(): bool
    {
        return $this->embeds !== [];
    }
}
