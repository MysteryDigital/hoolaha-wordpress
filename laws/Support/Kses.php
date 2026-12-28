<?php
/**
 * A port of the parts of wp-includes/kses.php that wp_kses_post() uses.
 *
 * Like core, a tag that is not allowed loses its tag only: <script>x</script>
 * becomes "x", the text stays. Limits against core: the allowed tag table is
 * written from memory of wp_kses_allowed_html('post'), CSS filtering is a
 * conservative allow list, and the pre_kses hooks are not run.
 */

declare(strict_types=1);

namespace Laws\Support;

final class Kses
{
    /** Attributes every allowed tag accepts (core _wp_add_global_attributes, aria-* and data-* handled by prefix). */
    private const GLOBAL_ATTRS = ['class', 'id', 'style', 'title', 'role', 'lang', 'dir', 'xml:lang', 'aria-describedby', 'aria-details', 'aria-label', 'aria-labelledby', 'aria-hidden'];

    /** @var array<string, list<string>> tag => extra attributes */
    private const POST_TAGS = [
        'address' => [], 'a' => ['href', 'rel', 'rev', 'name', 'target', 'download'], 'abbr' => [], 'acronym' => [],
        'area' => ['alt', 'coords', 'href', 'nohref', 'shape', 'target'], 'article' => ['align'], 'aside' => ['align'],
        'audio' => ['autoplay', 'controls', 'loop', 'muted', 'preload', 'src'], 'b' => [], 'bdo' => [], 'big' => [],
        'blockquote' => ['cite'], 'br' => [], 'button' => ['disabled', 'name', 'type', 'value'], 'caption' => ['align'],
        'cite' => [], 'code' => [], 'col' => ['align', 'char', 'charoff', 'span', 'valign', 'width'],
        'colgroup' => ['align', 'char', 'charoff', 'span', 'valign', 'width'], 'del' => ['datetime'], 'dd' => [], 'dfn' => [],
        'details' => ['align', 'open'], 'div' => ['align'], 'dl' => [], 'dt' => [], 'em' => [], 'fieldset' => [],
        'figure' => ['align'], 'figcaption' => ['align'], 'font' => ['color', 'face', 'size'], 'footer' => ['align'],
        'h1' => ['align'], 'h2' => ['align'], 'h3' => ['align'], 'h4' => ['align'], 'h5' => ['align'], 'h6' => ['align'],
        'header' => ['align'], 'hgroup' => ['align'], 'hr' => ['align', 'noshade', 'size', 'width'], 'i' => [],
        'img' => ['alt', 'align', 'border', 'height', 'hspace', 'loading', 'longdesc', 'vspace', 'src', 'usemap', 'width', 'srcset', 'sizes', 'decoding'],
        'ins' => ['datetime', 'cite'], 'kbd' => [], 'label' => ['for'], 'legend' => ['align'], 'li' => ['align', 'value'],
        'main' => ['align'], 'mark' => [], 'menu' => ['type'], 'nav' => ['align'], 'p' => ['align'], 'pre' => ['width'],
        'q' => ['cite'], 'rp' => [], 'rt' => [], 'ruby' => [], 's' => [], 'samp' => [], 'span' => ['align'], 'section' => ['align'],
        'small' => [], 'strike' => [], 'strong' => [], 'sub' => [], 'summary' => ['align'], 'sup' => [],
        'table' => ['align', 'bgcolor', 'border', 'cellpadding', 'cellspacing', 'rules', 'summary', 'width'], 'tbody' => ['align', 'char', 'charoff', 'valign'],
        'td' => ['abbr', 'align', 'axis', 'bgcolor', 'char', 'charoff', 'colspan', 'headers', 'height', 'nowrap', 'rowspan', 'scope', 'valign', 'width'],
        'tfoot' => ['align', 'char', 'charoff', 'valign'],
        'th' => ['abbr', 'align', 'axis', 'bgcolor', 'char', 'charoff', 'colspan', 'headers', 'height', 'nowrap', 'rowspan', 'scope', 'valign', 'width'],
        'thead' => ['align', 'char', 'charoff', 'valign'], 'title' => [], 'tr' => ['align', 'bgcolor', 'char', 'charoff', 'valign'],
        'track' => ['default', 'kind', 'label', 'src', 'srclang'], 'tt' => [], 'u' => [], 'ul' => ['type'], 'ol' => ['start', 'type', 'reversed'],
        'var' => [], 'video' => ['autoplay', 'controls', 'height', 'loop', 'muted', 'playsinline', 'poster', 'preload', 'src', 'width'],
    ];

    /** Tags and attributes of wp_filter_kses() (post titles and excerpts of users without unfiltered_html). */
    private const BASIC_TAGS = [
        'a' => ['href', 'title'], 'abbr' => ['title'], 'acronym' => ['title'], 'b' => [], 'blockquote' => ['cite'], 'cite' => [],
        'code' => [], 'del' => ['datetime'], 'em' => [], 'i' => [], 'q' => ['cite'], 'strike' => [], 'strong' => [],
    ];

    /** Attributes whose value is a URL (core wp_kses_uri_attributes). */
    private const URI_ATTRS = ['action', 'archive', 'background', 'cite', 'classid', 'codebase', 'data', 'formaction', 'href', 'icon', 'longdesc', 'manifest', 'poster', 'profile', 'src', 'usemap', 'xmlns'];

    /** Named entities core accepts (a common subset of core's list). */
    private const ENTITIES = ['nbsp', 'iexcl', 'cent', 'pound', 'curren', 'yen', 'brvbar', 'sect', 'uml', 'copy', 'ordf', 'laquo', 'not', 'shy', 'reg', 'macr', 'deg', 'plusmn', 'sup2', 'sup3', 'acute', 'micro', 'para', 'middot', 'cedil', 'sup1', 'ordm', 'raquo', 'frac14', 'frac12', 'frac34', 'iquest', 'times', 'divide', 'amp', 'lt', 'gt', 'quot', 'apos', 'ndash', 'mdash', 'lsquo', 'rsquo', 'ldquo', 'rdquo', 'bull', 'hellip', 'euro', 'trade', 'larr', 'rarr', 'uarr', 'darr', 'harr', 'check', 'colon'];

    /** wp_kses_post() on unslashed text. */
    public static function post(string $content): string
    {
        return self::filter($content, self::POST_TAGS);
    }

    /** wp_filter_kses(): the small tag list. */
    public static function basic(string $content): string
    {
        return self::filter($content, self::BASIC_TAGS, false);
    }

    /**
     * @param array<string, list<string>> $tags
     */
    private static function filter(string $content, array $tags, bool $global_attrs = true): string
    {
        $content = str_replace("\0", '', $content);
        $content = self::normalize_entities($content);
        return (string) preg_replace_callback(
            '%(<!--.*?(-->|$))|(<[^>]*(?:>|$))|(>)%',
            static fn (array $m): string => self::split_callback($m[0], $tags, $global_attrs),
            $content
        );
    }

    /** @param array<string, list<string>> $tags */
    private static function split_callback(string $content, array $tags, bool $global_attrs): string
    {
        if ($content[0] !== '<') {
            return '&gt;';
        }
        if (str_starts_with($content, '<!--')) {
            $content = str_replace(['<!--', '-->'], '', $content);
            // Core runs the comment text through kses again until it is stable.
            for ($i = 0; $i < 10; $i++) {
                $next = self::filter($content, $tags, $global_attrs);
                if ($next === $content) {
                    break;
                }
                $content = $next;
            }
            return '<!--' . $content . '-->';
        }
        if (! preg_match('%^<\s*(/\s*)?([a-zA-Z0-9-]+)([^>]*)>?$%', $content, $m)) {
            return '';
        }
        $slash = trim($m[1]);
        $elem = $m[2];
        $attrs = $m[3];
        $low = strtolower($elem);
        if (! isset($tags[$low])) {
            return '';
        }
        if ($slash !== '') {
            return "</$elem>";
        }
        $xhtml_slash = preg_match('%\s*/\s*$%', $attrs) ? ' /' : '';
        $allowed = array_merge($tags[$low], $global_attrs ? self::GLOBAL_ATTRS : []);
        $out = '';
        foreach (self::hair($attrs) as [$name, $value, $valueless]) {
            $lname = strtolower($name);
            $ok = in_array($lname, $allowed, true) || ($global_attrs && (str_starts_with($lname, 'data-') && strlen($lname) > 5 || str_starts_with($lname, 'aria-') && in_array($lname, self::GLOBAL_ATTRS, true)));
            if (! $ok) {
                continue;
            }
            if ($valueless) {
                $out .= " $lname";
                continue;
            }
            if (in_array($lname, self::URI_ATTRS, true)) {
                $value = Kses::bad_protocol($value, Wp_Text::allowed_protocols());
            }
            if ($lname === 'style') {
                $value = self::safe_css($value);
                if ($value === '') {
                    continue;
                }
            }
            $out .= " $lname=\"$value\"";
        }
        return "<$elem$out$xhtml_slash>";
    }

    /**
     * Attribute parser (core wp_kses_hair, simplified: same quoting rules). Duplicates are dropped.
     *
     * @return list<array{string, string, bool}> name, value, valueless
     */
    private static function hair(string $attrs): array
    {
        $result = [];
        $seen = [];
        $attrs = trim($attrs);
        while ($attrs !== '') {
            if (! preg_match('/^([-a-zA-Z:_][-a-zA-Z0-9:_.]*)(\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'<>=`]+)))?/', $attrs, $m)) {
                $attrs = ltrim(substr($attrs, 1));
                continue;
            }
            $name = strtolower($m[1]);
            $has_value = ($m[2] ?? '') !== '';
            $value = ($m[3] ?? '') !== '' ? $m[3] : (($m[4] ?? '') !== '' ? $m[4] : ($m[5] ?? ''));
            if (! isset($seen[$name])) {
                $seen[$name] = true;
                $result[] = [$m[1], str_replace('"', '&quot;', $value), ! $has_value];
            }
            $attrs = ltrim(substr($attrs, strlen($m[0])));
        }
        return $result;
    }

    /** Conservative CSS filter: simple declarations of known properties, no urls, no expressions. */
    private static function safe_css(string $css): string
    {
        $css = html_entity_decode($css, ENT_QUOTES | ENT_HTML5);
        if (preg_match('/\\\\|\/\*|expression|javascript|url\s*\(|@import|behavior|binding|<|>/i', $css)) {
            return '';
        }
        $ok = ['color', 'background-color', 'font-size', 'font-weight', 'font-style', 'text-align', 'text-decoration', 'margin', 'margin-top', 'margin-bottom', 'margin-left', 'margin-right', 'padding', 'padding-top', 'padding-bottom', 'padding-left', 'padding-right', 'width', 'height', 'max-width', 'line-height', 'border', 'border-collapse', 'vertical-align', 'list-style-type', 'display'];
        $kept = [];
        foreach (explode(';', $css) as $decl) {
            if (! str_contains($decl, ':')) {
                continue;
            }
            [$prop, $val] = array_map('trim', explode(':', $decl, 2));
            if (in_array(strtolower($prop), $ok, true) && preg_match('/^[#a-zA-Z0-9 ,.%()\-]*$/', $val) && $val !== '') {
                $kept[] = strtolower($prop) . ':' . $val;
            }
        }
        return implode(';', $kept);
    }

    /** wp_kses_normalize_entities(): a lone ampersand becomes &amp;, unknown named entities are escaped. */
    public static function normalize_entities(string $content): string
    {
        $content = str_replace('&', '&amp;', $content);
        $content = (string) preg_replace_callback('/&amp;([A-Za-z][A-Za-z0-9]{0,24});/', static fn (array $m): string => in_array($m[1], self::ENTITIES, true) ? "&{$m[1]};" : $m[0], $content);
        $content = (string) preg_replace_callback('/&amp;#(0*[0-9]{1,7});/', static fn (array $m): string => self::valid_codepoint((int) $m[1]) ? '&#' . ltrim($m[1], '0') . ';' : $m[0], $content);
        return (string) preg_replace_callback('/&amp;#[Xx](0*[0-9A-Fa-f]{1,6});/', static fn (array $m): string => self::valid_codepoint((int) hexdec($m[1])) ? '&#x' . ltrim($m[1], '0') . ';' : $m[0], $content);
    }

    private static function valid_codepoint(int $cp): bool
    {
        return $cp === 9 || $cp === 10 || $cp === 13 || ($cp >= 32 && $cp <= 0xD7FF) || ($cp >= 0xE000 && $cp <= 0xFFFD) || ($cp >= 0x10000 && $cp <= 0x10FFFF);
    }

    /**
     * wp_kses_bad_protocol(): a scheme that is not allowed is cut off, so
     * "javascript:alert(1)" becomes "alert(1)".
     *
     * @param list<string> $allowed
     */
    public static function bad_protocol(string $content, array $allowed): string
    {
        $content = str_replace("\0", '', $content);
        for ($i = 0; $i < 20; $i++) {
            $original = $content;
            $content = self::bad_protocol_once($content, $allowed);
            if ($original === $content) {
                break;
            }
        }
        return $content;
    }

    /** @param list<string> $allowed */
    private static function bad_protocol_once(string $content, array $allowed): string
    {
        $parts = preg_split('/:|&#0*58;|&#x0*3a;|&colon;/i', $content, 2);
        // Only a run of letters, digits, spaces and entities before the colon can be a scheme.
        if ($parts !== false && isset($parts[1]) && preg_match('/^(&[^;]*;|[\sA-Za-z0-9])*$/', $parts[0])) {
            $scheme = strtolower((string) preg_replace('/\s/', '', str_replace("\0", '', html_entity_decode($parts[0], ENT_QUOTES | ENT_HTML5))));
            return (in_array($scheme, $allowed, true) ? $scheme . ':' : '') . trim($parts[1]);
        }
        return $content;
    }
}
