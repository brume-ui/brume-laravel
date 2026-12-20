<?php

namespace Brume\Settings;

use Brume\BrumeServiceProvider;
use Brume\Support\Color;
use Brume\Uploads\PrivateUploads;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The admin's name, logo, accent and menu position: the stored setting when it is valid, else config.
 * Values are resolved once per instance (a request), so a bad stored value logs one warning per request.
 */
class Branding
{
    private const MENU_POSITIONS = ['side', 'top'];

    /** @var array<string, mixed> */
    private array $resolved = [];

    public function name(): string
    {
        return $this->resolved('name', function (): string {
            $value = $this->stored('brume.name');

            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
            if ($value !== null) {
                $this->invalid('brume.name');
            }

            return (string) config('brume.name');
        });
    }

    public function logoUrl(): ?string
    {
        return $this->resolved('logo', function (): ?string {
            $path = $this->stored('brume.logo');

            if ($path === null) {
                return null;
            }
            if (! is_string($path)) {
                $this->invalid('brume.logo');

                return null;
            }

            try {
                $name = config('brume.uploads.disk', 'public');
                if (PrivateUploads::enabled($name)) {
                    return null;
                }
                $disk = Storage::disk($name);

                return $disk->exists($path) ? $disk->url($path) : null;
            } catch (Throwable) {
                $this->invalid('brume.logo');

                return null;
            }
        });
    }

    public function accent(): string
    {
        return $this->resolved('accent', function (): string {
            $value = $this->stored('brume.accent');

            if ($value !== null) {
                if (Color::isHex($value) && Color::contrast('#ffffff', $value) >= BrumeServiceProvider::MIN_ACCENT_CONTRAST) {
                    return $value;
                }
                $this->invalid('brume.accent');
            }

            return self::configAccent();
        });
    }

    /** The accent used when none is stored: the config's when it is a hex colour, else Brume's default. */
    public static function configAccent(): string
    {
        $config = config('brume.layout.accent');

        return Color::isHex($config) ? $config : Color::DEFAULT_ACCENT;
    }

    public function menuPosition(): string
    {
        return $this->resolved('menu_position', function (): string {
            $value = $this->stored('brume.menu_position');

            if ($value !== null) {
                if (in_array($value, self::MENU_POSITIONS, true)) {
                    return $value;
                }
                $this->invalid('brume.menu_position');
            }

            return (string) config('brume.layout.menu_position');
        });
    }

    private function stored(string $key): mixed
    {
        return app(SettingsStore::class)->get($key);
    }

    private function invalid(string $key): void
    {
        Log::warning(__('brume::settings.invalid', ['key' => $key]));
    }

    private function resolved(string $name, callable $resolve): mixed
    {
        return array_key_exists($name, $this->resolved) ? $this->resolved[$name] : $this->resolved[$name] = $resolve();
    }
}
