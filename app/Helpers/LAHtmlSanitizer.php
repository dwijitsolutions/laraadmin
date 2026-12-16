<?php

/***
 * Code generated using LaraAdmin
 * Help: https://laraadmin.com
 * LaraAdmin is open-sourced software licensed under the MIT license.
 * Developed by: Dwij IT Solutions
 * Developer Website: https://dwijitsolutions.com
 */

namespace App\Helpers;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;
use Symfony\Component\HtmlSanitizer\Visitor\AttributeSanitizer\AttributeSanitizerInterface;

/**
 * Cleans rich text (HTML field type, blog post content) before it is stored or shown.
 *
 * Keeps the formatting the Summernote editor produces: text, headings, lists, tables, links, images,
 * inline styles and classes, and video embeds from the hosts in config('laraadmin.html_sanitizer.iframe_hosts').
 * Removes scripts, event handlers (onerror, onclick...), javascript: URLs, forms, SVG and other active content.
 *
 * LAHtmlSanitizer::clean($html)
 */
class LAHtmlSanitizer implements AttributeSanitizerInterface
{
    /**
     * CSS properties that can cover or restyle the rest of the page, or run code in old browsers.
     */
    public const BLOCKED_CSS_PROPERTIES = ['position', 'behavior', '-moz-binding', 'z-index'];

    /**
     * @var HtmlSanitizer|null
     */
    private static $sanitizer = null;

    /**
     * Clean an HTML string.
     *
     * @param  string|null  $html
     * @return string
     */
    public static function clean($html)
    {
        if ($html === null || $html === '') {
            return '';
        }
        if (self::$sanitizer === null) {
            self::$sanitizer = new HtmlSanitizer(self::config());
        }

        return self::$sanitizer->sanitize((string) $html);
    }

    /**
     * The sanitizer configuration.
     *
     * @return HtmlSanitizerConfig
     */
    public static function config()
    {
        return (new HtmlSanitizerConfig)
            ->allowSafeElements()
            ->allowRelativeLinks()
            ->allowRelativeMedias()
            ->allowAttribute('class', '*')
            ->allowAttribute('style', '*')
            ->allowElement('iframe', ['src', 'width', 'height', 'frameborder', 'allowfullscreen', 'class', 'style'])
            ->withAttributeSanitizer(new self)
            ->withMaxInputLength(-1);
    }

    public function getSupportedElements(): ?array
    {
        return null;
    }

    public function getSupportedAttributes(): ?array
    {
        return ['style', 'src'];
    }

    /**
     * Filter inline styles and limit iframes to known video hosts. Symfony already checks link targets.
     */
    public function sanitizeAttribute(string $element, string $attribute, string $value, HtmlSanitizerConfig $config): ?string
    {
        if ($attribute === 'style') {
            return self::cleanStyle($value);
        }
        if ($attribute === 'src' && $element === 'iframe') {
            $host = strtolower((string) parse_url($value, PHP_URL_HOST));
            $hosts = config('laraadmin.html_sanitizer.iframe_hosts', []);

            return str_starts_with(strtolower($value), 'https://') && in_array($host, $hosts, true) ? $value : null;
        }

        return $value;
    }

    /**
     * Keep plain "property: value" declarations; drop ones that load URLs, use CSS escapes or move the element.
     *
     * @param  string  $style
     * @return string|null
     */
    public static function cleanStyle($style)
    {
        $kept = [];
        foreach (explode(';', $style) as $declaration) {
            $parts = explode(':', $declaration, 2);
            if (count($parts) !== 2) {
                continue;
            }
            $property = strtolower(trim($parts[0]));
            $value = trim($parts[1]);
            if (! preg_match('/^-?[a-z][a-z-]*$/', $property) || in_array($property, self::BLOCKED_CSS_PROPERTIES, true)) {
                continue;
            }
            if ($value === '' || preg_match('/url\s*\(|expression\s*\(|javascript:|@import|[\\\\<>]/i', $value)) {
                continue;
            }
            $kept[] = $property.': '.$value;
        }

        return count($kept) ? implode('; ', $kept).';' : null;
    }
}
