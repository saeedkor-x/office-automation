<?php

namespace App\Support;

use HTMLPurifier;
use HTMLPurifier_Config;
use HTMLPurifier_URIFilter;
use Illuminate\Container\Attributes\Scoped;

#[Scoped]
final class AnnouncementContentSanitizer
{
    private HTMLPurifier $purifier;

    public function __construct()
    {
        $config = HTMLPurifier_Config::createDefault();
        $config->set('Cache.DefinitionImpl', null);
        $config->set('HTML.Allowed', 'p,br,h2,h3,strong,em,b,i,ul,ol,li,a[href]');
        $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true]);
        $config->getDefinition('URI')->addFilter(new class extends HTMLPurifier_URIFilter
        {
            public $name = 'AnnouncementLinks';

            public function filter(&$uri, $config, $context): bool
            {
                if ($uri->scheme === null) {
                    return $uri->host === null && ! str_starts_with($uri->path, '//')
                        && ! str_contains($uri->path, '\\');
                }

                return in_array(strtolower($uri->scheme), ['http', 'https'], true)
                    && $uri->host !== null && $uri->host !== '';
            }
        }, $config);
        $this->purifier = new HTMLPurifier($config);
    }

    public function clean(string $html): string
    {
        return $this->purifier->purify($html);
    }

    /** Accepts the purifier's allowlisted output. Preserve inline text and Persian ZWNJ. */
    public function visibleText(string $cleanHtml): string
    {
        $separated = preg_replace('~</?(?:p|br|h[23]|ul|ol|li)\b[^>]*>~i', ' ', $cleanHtml);
        $text = html_entity_decode(strip_tags($separated), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim(preg_replace('/[\s\p{Z}]+/u', ' ', $text));
    }
}
