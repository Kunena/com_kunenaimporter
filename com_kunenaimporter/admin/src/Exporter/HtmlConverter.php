<?php

/**
 * Kunena Importer component
 *
 * @package     Kunena.com_kunenaimporter
 * @copyright   (C) 2008 - 2026 Kunena Team. All rights reserved.
 * @license     GNU General Public License version 3 or later
 * @link        https://www.kunena.org
 */

namespace Kunena\Component\Importer\Administrator\Exporter;

\defined('_JEXEC') or die;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * HTML of a forum into the BBCode of Kunena: paragraphs, line breaks, bold and the other styles, colours and sizes,
 * alignment, links, images, lists, tables, headings, code and quotes. The forums which store HTML share it; what differs
 * between them is an option:
 *
 * - newlines: 'space' (HTML: a new line of the source is a space) or 'break' (WordPress: a new line is a line break);
 * - url: a callable which gives the address of a link or an image as Kunena should have it (relative addresses of the
 *   site, or [attachment] of an image which is an attachment: return a string starting with "[" to put BBCode instead
 *   of the image);
 * - smiley: a callable which gives the text of an image which is a smiley of the forum, or null;
 * - quote: a callable which gives the name and the id of the post of a quote from its blockquote, or null to read them
 *   from its title (the name before "wrote:", the id from a link to the post or from data-postid);
 * - element: a callable which converts an element in its own way (gets the element and the BBCode of its children),
 *   or returns null for the default.
 *
 * @since  8.0.0
 */
class HtmlConverter
{
    /**
     * The elements which are blocks: the white space next to them is not a line break.
     */
    private const array BLOCKS = ['p', 'div', 'blockquote', 'pre', 'ul', 'ol', 'li', 'dl', 'dt', 'dd', 'h1', 'h2', 'h3',
        'h4', 'h5', 'h6', 'hr', 'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th', 'br', 'center', 'figure', 'figcaption'];

    /** The sizes of Kunena (1 to 6) of the sizes of the HTML font (1 to 7). */
    private const array FONT_SIZES = [1 => 1, 2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6, 7 => 6];

    private bool $breaks;

    /** @var array<string, ?callable> */
    private array $hooks;

    public function __construct(array $options = [])
    {
        $this->breaks = ($options['newlines'] ?? 'space') === 'break';
        $this->hooks  = [
            'url'     => $options['url'] ?? null,
            'smiley'  => $options['smiley'] ?? null,
            'quote'   => $options['quote'] ?? null,
            'element' => $options['element'] ?? null,
        ];
    }

    public function convert(string $html): string
    {
        $html = str_replace(["\r\n", "\r"], "\n", $html);

        if (trim($html) === '') {
            return '';
        }

        // A line break of the editor followed by a new line of the source is one line break.
        $html = preg_replace('#(<br\s*/?>)[ \t]*\n[ \t]*#i', '$1', $html);

        if (!$this->breaks) {
            // A new line of HTML is a space, but the code keeps its lines: the parser keeps them in the text nodes of <pre>.
            $html = preg_replace_callback(
                '#(<pre\b.*?</pre>)|\n#is',
                static fn (array $m): string => isset($m[1]) && $m[1] !== '' ? $m[1] : ' ',
                $html
            );
        }

        $doc = new DOMDocument();
        $old = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><html><body><div>' . $html . '</div></body></html>', LIBXML_NONET);
        $root = $doc->getElementsByTagName('div')->item(0);
        $text = $root instanceof DOMElement ? $this->children($root, false) : strip_tags($html);
        libxml_clear_errors();
        libxml_use_internal_errors($old);

        // No-break spaces of the editors are spaces; no spaces at the end of a line, and one empty line at most.
        $text = str_replace("\u{a0}", ' ', $text);
        $text = preg_replace("#[ \t]+\n#", "\n", $text);
        $text = preg_replace("#\n[ \t]+(?=\[(?:/?(?:li|ul|ol|tr|td|th|table|quote|list)\b|\*))#", "\n", $text);

        return trim(preg_replace("#\n{3,}#", "\n\n", $text));
    }

    private static function isBlock(?DOMNode $node): bool
    {
        return $node instanceof DOMElement && \in_array(strtolower($node->tagName), self::BLOCKS, true);
    }

    private function children(DOMNode $node, bool $pre): string
    {
        $output = '';

        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $output .= $this->element($child, $pre);
            } elseif ($child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE) {
                $text = (string) $child->nodeValue;

                // White space between blocks (the new lines between the items of a list) is not a line break.
                if (!$pre && trim($text) === '' && (self::isBlock($child->previousSibling) || self::isBlock($child->nextSibling)
                    || (!$child->previousSibling && self::isBlock($node)) || (!$child->nextSibling && self::isBlock($node)))) {
                    continue;
                }

                $output .= $pre ? $text : preg_replace('#[ \t]+#', ' ', $text);
            }
        }

        return $output;
    }

    private function url(string $url, string $type): string
    {
        $url = trim($url);

        return $this->hooks['url'] && $url !== '' ? (string) ($this->hooks['url'])($url, $type) : $url;
    }

    private function element(DOMElement $node, bool $pre): string
    {
        $tag = strtolower($node->tagName);

        if ($tag === 'pre' || ($tag === 'code' && !$pre)) {
            // The text of the code as it is: the tags in it are left out.
            $code = rtrim($this->children($node, true), "\n");
            $code = $tag === 'pre' ? ltrim($code, "\n") : $code;

            if ($tag === 'code' && !str_contains($code, "\n") && !$this->isOnlyChild($node)) {
                // Code in a line of text (a name of a function): Kunena has no inline code, it is kept as monospace.
                return "[font=monospace]{$code}[/font]";
            }

            return $tag === 'pre' || $this->isOnlyChild($node) ? "\n[code]{$code}[/code]\n" : "[code]{$code}[/code]";
        }

        if ($pre) {
            return $tag === 'br' ? "\n" : $this->children($node, true);
        }

        if (\in_array($tag, ['script', 'style', 'head', 'title', 'noscript', 'template', 'button', 'input', 'select', 'textarea', 'form'], true)) {
            return '';
        }

        if ($tag === 'blockquote') {
            return "\n" . $this->blockquote($node) . "\n";
        }

        $output = $this->children($node, false);

        if ($this->hooks['element']) {
            $own = ($this->hooks['element'])($node, $output);

            if ($own !== null) {
                return (string) $own;
            }
        }

        switch ($tag) {
            case 'br':
                return "\n";
            case 'b':
            case 'strong':
                return $this->wrap('b', $output);
            case 'i':
            case 'em':
            case 'cite':
            case 'var':
            case 'dfn':
                return $this->wrap('i', $output);
            case 'u':
            case 'ins':
                return $this->wrap('u', $output);
            case 's':
            case 'del':
            case 'strike':
                return $this->wrap('s', $output);
            case 'sup':
            case 'sub':
                return $this->wrap($tag, $output);
            case 'tt':
            case 'kbd':
            case 'samp':
                return trim($output) === '' ? $output : "[font=monospace]{$output}[/font]";
            case 'big':
                return trim($output) === '' ? $output : "[size=4]{$output}[/size]";
            case 'small':
                return trim($output) === '' ? $output : "[size=2]{$output}[/size]";
            case 'mark':
                return trim($output) === '' ? $output : "[highlight]{$output}[/highlight]";
            case 'span':
                return $this->style($node, $output);
            case 'font':
                return $this->font($node, $output);
            case 'a':
                return $this->link($node, $output);
            case 'img':
                return $this->image($node);
            case 'iframe':
            case 'embed':
            case 'video':
            case 'audio':
                // A video of YouTube or another site: its address, which Kunena shows as the video.
                $src = $this->url($node->getAttribute('src') ?: $node->getAttribute('data-src'), 'media');

                return $src === '' ? '' : "\n{$src}\n";
            case 'h1':
            case 'h2':
            case 'h3':
            case 'h4':
            case 'h5':
            case 'h6':
                $size = 7 - (int) $tag[1];

                return "\n[size={$size}][b]" . trim($output) . "[/b][/size]\n";
            case 'ul':
            case 'ol':
                return "\n[{$tag}]\n{$output}[/{$tag}]\n";
            case 'li':
                return '[li]' . trim($output) . "[/li]\n";
            case 'dt':
                return "\n[b]" . trim($output) . "[/b]\n";
            case 'dd':
                return '[indent]' . trim($output) . "[/indent]\n";
            case 'hr':
                return "\n[hr]\n";
            case 'table':
                return "\n[table]{$output}[/table]\n";
            case 'tr':
                return "[tr]{$output}[/tr]";
            case 'td':
            case 'th':
                return "[{$tag}]" . trim($output) . "[/{$tag}]";
            case 'center':
                return "\n[center]" . trim($output, "\n") . "[/center]\n";
            case 'figcaption':
                return "\n[i]" . trim($output) . "[/i]\n";
            case 'p':
                $output = trim($output, "\n");

                if (trim($output) === '') {
                    return '';
                }

                return "\n" . $this->align($node, $output) . "\n\n";
            case 'div':
            case 'figure':
            case 'section':
            case 'article':
            case 'header':
            case 'footer':
            case 'aside':
                return "\n" . $this->align($node, trim($output, "\n")) . "\n";
            default:
                return $output;
        }
    }

    private function isOnlyChild(DOMElement $node): bool
    {
        $parent = $node->parentNode;

        return $parent instanceof DOMElement && self::isBlock($parent) && trim((string) $parent->textContent) === trim((string) $node->textContent);
    }

    private function wrap(string $tag, string $output): string
    {
        return trim($output) === '' ? $output : "[{$tag}]{$output}[/{$tag}]";
    }

    /**
     * The alignment of a block (style="text-align: center;", align="center", or the classes of the editors).
     */
    private function align(DOMElement $node, string $output): string
    {
        $style = $node->getAttribute('style');

        if (preg_match('#text-align:\s*(left|right|center|justify)#i', $style, $align)
            || preg_match('#^(left|right|center|justify)$#i', $node->getAttribute('align'), $align)
            || preg_match('#\b(?:align|has-text-align-|text-)(left|right|center)\b#', $node->getAttribute('class'), $align)) {
            $align = strtolower($align[1]);

            // Kunena has no justify: a justified text is a text.
            if ($align !== 'justify') {
                $output = "[{$align}]{$output}[/{$align}]";
            }
        }

        if (preg_match('#(?:margin|padding)-left:\s*(\d+)#i', $style, $indent) && (int) $indent[1] >= 20) {
            $output = "[indent]{$output}[/indent]";
        }

        return $output;
    }

    /**
     * The styles of a span of the editors: underline, line-through, bold, italic, colour, size and monospace.
     */
    private function style(DOMElement $node, string $output): string
    {
        $style = $node->getAttribute('style');

        if ($style === '' || trim($output) === '') {
            return $output;
        }

        if (preg_match('#text-decoration[^;]*underline#i', $style)) {
            $output = "[u]{$output}[/u]";
        }

        if (preg_match('#text-decoration[^;]*line-through#i', $style)) {
            $output = "[s]{$output}[/s]";
        }

        if (preg_match('#font-weight:\s*(bold|[6-9]00)#i', $style)) {
            $output = "[b]{$output}[/b]";
        }

        if (preg_match('#font-style:\s*italic#i', $style)) {
            $output = "[i]{$output}[/i]";
        }

        if (preg_match('#font-family:[^;]*\b(monospace|courier)#i', $style)) {
            $output = "[font=monospace]{$output}[/font]";
        }

        if (preg_match('#(?<![-\w])color:\s*(\#[0-9a-f]{3,6}|rgb\([\d\s,]+\)|[a-z]+)#i', $style, $color)) {
            $output = '[color=' . $this->color($color[1]) . "]{$output}[/color]";
        }

        if (preg_match('#font-size:\s*([\d.]+)(px|pt|em|rem|%)|font-size:\s*(xx-small|x-small|small|medium|large|x-large|xx-large)#i', $style, $size)) {
            $kunena = $this->size($size);

            if ($kunena !== 3) {
                $output = "[size={$kunena}]{$output}[/size]";
            }
        }

        return $output;
    }

    private function font(DOMElement $node, string $output): string
    {
        if (trim($output) === '') {
            return $output;
        }

        if ($node->getAttribute('color') !== '') {
            $output = '[color=' . $this->color($node->getAttribute('color')) . "]{$output}[/color]";
        }

        if (preg_match('#^[+-]?\d$#', $node->getAttribute('size'))) {
            $size   = $node->getAttribute('size');
            $size   = $size[0] === '+' || $size[0] === '-' ? 3 + (int) $size : (int) $size;
            $kunena = self::FONT_SIZES[max(1, min(7, $size))];

            if ($kunena !== 3) {
                $output = "[size={$kunena}]{$output}[/size]";
            }
        }

        return $this->style($node, $output);
    }

    /**
     * A colour of CSS as Kunena knows it: a name or #rrggbb.
     */
    private function color(string $color): string
    {
        if (preg_match('#rgb\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)#i', $color, $rgb)) {
            return \sprintf('#%02x%02x%02x', min(255, (int) $rgb[1]), min(255, (int) $rgb[2]), min(255, (int) $rgb[3]));
        }

        return strtolower(trim($color));
    }

    /**
     * The size of Kunena (1 to 6, 3 is the text) of a font-size of CSS.
     */
    private function size(array $match): int
    {
        $names = ['xx-small' => 1, 'x-small' => 1, 'small' => 2, 'medium' => 3, 'large' => 4, 'x-large' => 5, 'xx-large' => 6];

        if (!empty($match[3])) {
            return $names[strtolower($match[3])] ?? 3;
        }

        $value = (float) $match[1];
        $px    = match (strtolower($match[2])) {
            'pt'        => $value * 4 / 3,
            'em', 'rem' => $value * 16,
            '%'         => $value * 16 / 100,
            default     => $value,
        };

        return match (true) {
            $px < 11  => 1,
            $px < 14  => 2,
            $px < 17  => 3,
            $px < 21  => 4,
            $px < 27  => 5,
            default   => 6,
        };
    }

    private function link(DOMElement $node, string $output): string
    {
        $href = $node->getAttribute('href');

        if (trim($href) === '' || str_starts_with(trim($href), '#') || stripos(trim($href), 'javascript:') === 0) {
            return $output;
        }

        if (stripos(trim($href), 'mailto:') === 0) {
            $email = substr(trim($href), 7);

            return trim($output) === '' || trim($output) === $email ? "[email]{$email}[/email]" : "[email={$email}]{$output}[/email]";
        }

        $href = $this->url($href, 'link');

        // A link of an image to the image itself (a thumbnail of the editor): the image is enough.
        if (preg_match('#^\[img(?: size=\d+)?\](.*)\[/img\]$#s', trim($output), $image) && $image[1] === $href) {
            return trim($output);
        }

        if (str_starts_with($href, '[')) {
            return $href;
        }

        // A link of the text to itself (the addresses which the editors make links of).
        if (trim($output) === '' || trim($output) === $href) {
            return "[url]{$href}[/url]";
        }

        return "[url={$href}]{$output}[/url]";
    }

    private function image(DOMElement $node): string
    {
        if ($this->hooks['smiley']) {
            $smiley = ($this->hooks['smiley'])($node);

            if ($smiley !== null) {
                return (string) $smiley;
            }
        }

        $src = $node->getAttribute('src') ?: $node->getAttribute('data-src');
        $src = $this->url($src, 'image');

        if ($src === '' || str_starts_with($src, 'data:')) {
            // An image in the text itself (base64): Kunena cannot show it, its text is kept.
            return $node->getAttribute('alt');
        }

        if (str_starts_with($src, '[')) {
            return $src;
        }

        $width = (int) $node->getAttribute('width');

        return $width > 0 ? "[img size={$width}]{$src}[/img]" : "[img]{$src}[/img]";
    }

    /**
     * A quote becomes the quote of Kunena, [quote="Name post=12"] (the messages keep their id). The editors put a title
     * with the name in the blockquote (<cite>, a div of class *quote-title or *quote-author, or a first strong "Name
     * wrote:"), and a link to the quoted post or its id in data-postid.
     */
    private function blockquote(DOMElement $node): string
    {
        $name = '';
        $post = (int) ($node->getAttribute('data-postid') ?: $node->getAttribute('data-post-id') ?: $node->getAttribute('data-post'));

        if ($this->hooks['quote']) {
            $own = ($this->hooks['quote'])($node);

            if (\is_array($own)) {
                [$name, $ownPost] = $own + ['', 0];
                $post             = (int) $ownPost ?: $post;
            }
        }

        if ($name === '') {
            $title = null;

            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement) {
                    $class = $child->getAttribute('class');
                    $tag   = strtolower($child->tagName);

                    if (preg_match('#quote[-_]?(?:title|author|header|by|name)|author|cite#i', $class) || $tag === 'cite'
                        || (\in_array($tag, ['strong', 'b'], true) && preg_match('#:\s*$#u', (string) $child->textContent))) {
                        $title = $child;
                    }

                    break;
                }

                if (trim((string) $child->nodeValue) !== '') {
                    break;
                }
            }

            if ($title) {
                foreach ($title->getElementsByTagName('a') as $link) {
                    if (!$post && preg_match('#[\#?&/](?:post-|p=|pid=|reply_id=|p)(\d+)\b#', $link->getAttribute('href'), $match)) {
                        $post = (int) $match[1];
                    }
                }

                $name = trim(preg_replace('#\s+#u', ' ', (string) $title->textContent));

                // "Name wrote:", "Name said:", "Quote from Name on 1 May": the name only.
                $name = preg_replace('#^(?:quote|quoting|zitat|citation)\s+(?:from|von|de)?\s*#iu', '', $name);
                $name = preg_replace('#\s+(?:on|am|le)\s+\d.*$#u', '', $name);
                $name = preg_replace('#^(.+?)\s+\S+:$#u', '$1', $name);
                $name = trim($name, " :\"\u{a0}");
                $title->parentNode->removeChild($title);
            }
        } else {
            // The hook gave the name: a title in the quote is left out.
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement && preg_match('#quote[-_]?(?:title|author|header)#i', $child->getAttribute('class'))) {
                    $node->removeChild($child);

                    break;
                }
            }
        }

        $text = trim($this->children($node, false), "\n");
        $name = str_replace(['"', ']'], '', $name);

        if ($name === '' && !$post) {
            return "[quote]{$text}[/quote]";
        }

        return '[quote="' . $name . ($post ? " post={$post}" : '') . "\"]{$text}[/quote]";
    }
}
