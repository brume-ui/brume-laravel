<?php

namespace Brume\Settings;

use Brume\BrumeManager;
use Brume\BrumeServiceProvider;
use Brume\Form\Form;
use Brume\Permissions\Permissions;
use Brume\Support\Color;
use Closure;
use Illuminate\Http\Request;

/**
 * Builds the 系統管理 → 設定 form (spec §5.4): the built-in 後台 section, then each Brume::settingsForm() closure in order.
 * Shown as tabs only when a developer added a section. Over a SettingsRecord holding the stored values; for a user without
 * `brume.settings.update` every field is read only and the page has no 儲存 (withoutSubmit()) and no upload URL.
 */
class SettingsForm
{
    public const ID = 'brume-settings';

    public function __construct(private BrumeManager $brume, private SettingsStore $store) {}

    public function build(Request $request): Form
    {
        $form = SettingsFormDeclaration::make(SettingsRecord::query())
            ->id(self::ID)
            ->name(__('brume::menu.settings'))
            ->title(__('brume::menu.settings'))
            ->presentation('page')
            ->after(['edit'], 'edit');
        $editable = app(Permissions::class)->shows('brume.settings.update', null, $request);
        if ($editable) {
            $form->submitTo('put', route('brume.settings.update', [], false))
                ->uploadUrl(route('brume.settings.upload', [], false));
        } else {
            // View only: no 儲存 at all (the fields are read only below; a PUT would get a 403 anyway).
            $form->withoutSubmit();
        }

        $form->section(__('brume::settings.section_brume'), $this->builtIn(...));
        $form->reserveBrumeKeys();
        foreach ($this->brume->settingsForms() as $declare) {
            $declare($form);
        }
        if (count($form->directNodes()) > 1) {
            $form->tabs();
        }

        if (! $editable) {
            foreach ($form->fields() as $field) {
                $field->readOnly();
            }
        }

        return $form->forRecord($this->record($form));
    }

    /**
     * Never stored keys show what is in effect without prefilling it (a first save would freeze the config into the DB):
     * name and accent as placeholders, the menu as a 依設定檔 choice whose '' value (null once saved) follows the config.
     */
    protected function builtIn(Form $form): void
    {
        $form->text('brume.name', __('brume::settings.fields.name'))
            ->rules('nullable|string|max:60')
            ->placeholder((string) config('brume.name'));
        // On brume.uploads.disk, where Branding::logoUrl() reads it. No SVG: it can carry script.
        $form->image('brume.logo', __('brume::settings.fields.logo'))
            ->accept(['image/png', 'image/jpeg', 'image/webp'])
            ->maxSize(1024)
            ->directory('brume/settings');
        $form->color('brume.accent', __('brume::settings.fields.accent'))
            ->rules([$this->contrastRule()])
            ->placeholder(Branding::configAccent());
        $positions = [
            'side' => __('brume::settings.menu_positions.side'),
            'top' => __('brume::settings.menu_positions.top'),
        ];
        $config = (string) config('brume.layout.menu_position');
        $form->radio('brume.menu_position', __('brume::settings.fields.menu_position'))->options([
            '' => __('brume::settings.menu_positions.config', ['position' => $positions[$config] ?? $config]),
            ...$positions,
        ]);
    }

    /** The rule Branding applies on read, so the page never stores an accent that would then be ignored. */
    protected function contrastRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && Color::isHex($value) && Color::contrast('#ffffff', $value) < BrumeServiceProvider::MIN_ACCENT_CONTRAST) {
                $fail(__('brume::settings.accent_contrast', ['min' => BrumeServiceProvider::MIN_ACCENT_CONTRAST]));
            }
        };
    }

    /** The stored settings, with each declared field's default where its key was never stored. */
    protected function record(Form $form): SettingsRecord
    {
        $stored = $this->store->all();
        // Branding ignores a logo that is not a path (or an upload value); the form shows it as empty, so it can be cleared.
        if (isset($stored['brume.logo']) && ! is_string($stored['brume.logo']) && ! is_array($stored['brume.logo'])) {
            $stored['brume.logo'] = null;
        }
        $defaults = [];
        foreach ($form->fields() as $path => $field) {
            if (! array_key_exists($path, $stored)) {
                $defaults[$path] = $field->valueFromJson([]);
            }
        }

        return SettingsRecord::fromSettings($defaults + $stored);
    }
}
