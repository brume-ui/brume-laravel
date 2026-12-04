<?php

namespace Brume\Widgets;

use Brume\Form\ButtonNode;
use InvalidArgumentException;

/**
 * The declaration checks every widget shares. Each error is thrown while the page is declared and
 * names the widget, so it is found in development rather than on a visitor's screen.
 */
final class Guard
{
    public const TONES = ['neutral', 'accent', 'success', 'warning', 'danger', 'info'];

    public const VARIANTS = ['primary', 'secondary', 'outline', 'ghost', 'danger'];

    public static function tone(string $widget, string $tone): string
    {
        if (! in_array($tone, self::TONES, true)) {
            throw new InvalidArgumentException("{$widget} 的色調「{$tone}」不存在，請改用 ".implode('、', self::TONES).' 其中之一。');
        }

        return $tone;
    }

    public static function variant(string $widget, string $variant): string
    {
        if (! in_array($variant, self::VARIANTS, true)) {
            throw new InvalidArgumentException("{$widget} 的按鈕樣式「{$variant}」不存在，請改用 ".implode('、', self::VARIANTS).' 其中之一。');
        }

        return $variant;
    }

    public static function size(string $widget, string $size): string
    {
        if (! in_array($size, ['sm', 'md', 'lg'], true)) {
            throw new InvalidArgumentException("{$widget} 的尺寸「{$size}」不存在，請改用 sm、md 或 lg。");
        }

        return $size;
    }

    /**
     * The renderer follows only an absolute http(s) URL with a host or a path with a single leading
     * slash (the rule of its button href); anything else, javascript: and data: included, is refused.
     * Stricter than Href::safe(), so it is also what Href::checked() would let through.
     */
    public static function href(string $widget, string $url): string
    {
        if (! ButtonNode::isHref($url)) {
            throw new InvalidArgumentException("{$widget} 的網址「{$url}」不允許：只能是 http(s) 的絕對網址，或以單一「/」開頭的路徑。");
        }

        return $url;
    }

    /**
     * A same-origin, root-relative path (a single leading slash). For the widgets that fetch from the
     * server (Modal::lazy, DialogForm, DialogTable): the fetch carries the session's CSRF token and
     * must never leave this site, so an absolute URL is refused even where Guard::href() allows it.
     */
    public static function path(string $widget, string $url): string
    {
        if (! str_starts_with($url, '/') || str_starts_with($url, '//') || ! ButtonNode::isHref($url)) {
            throw new InvalidArgumentException("{$widget} 的網址「{$url}」不允許：必須是本站的路徑，以單一「/」開頭（例如 /admin/fragments/x），不能是完整網址。");
        }

        return $url;
    }

    /** A key that can stand in the URL hash `#<tabsKey>=<tabKey>` without escaping. */
    public static function hashKey(string $widget, string $key, string $what): string
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/', $key) !== 1) {
            throw new InvalidArgumentException("{$widget} 的{$what}「{$key}」只能用英文字母、數字、底線和連字號（它會出現在網址 hash 裡）。");
        }

        return $key;
    }
}
