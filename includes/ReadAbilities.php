<?php

declare(strict_types=1);

namespace EtchWpMcp;

use WP_Error;
use WP_Post;
use WP_Query;

final class ReadAbilities
{
    private const PREFIX = 'etchwp-mcp/';
    private const STRING = ['type' => 'string'];
    private const INTEGER = ['type' => 'integer'];
    private const PAGE = ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000];
    private const PER_PAGE = ['type' => 'integer', 'minimum' => 1, 'maximum' => 50];

    public static function canRead(): bool
    {
        return is_user_logged_in() && current_user_can('edit_posts');
    }

    private static function isReadablePage(?WP_Post $post): bool
    {
        return $post && $post->post_type === 'page' && $post->post_password === '' &&
            in_array($post->post_status, ['publish', 'draft', 'pending', 'private', 'future'], true) &&
            current_user_can('read_post', $post->ID) &&
            ($post->post_status === 'publish' || current_user_can('edit_post', $post->ID));
    }

    public static function names(): array
    {
        return array_map(static fn(string $name): string => self::PREFIX . $name, array_keys(self::definitions()));
    }

    public static function register(): void
    {
        foreach (self::definitions() as $name => $definition) {
            wp_register_ability(self::PREFIX . $name, $definition + [
                'category' => 'etchwp-mcp',
                'input_schema' => self::object([]) + ['default' => []],
                'permission_callback' => [self::class, 'canRead'],
                'meta' => [
                    'public' => false,
                    'annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true],
                    'mcp' => ['public' => true, 'type' => 'tool'],
                ],
            ]);
        }
    }

    private static function definitions(): array
    {
        $pageItem = self::object(['id' => self::INTEGER, 'title' => self::STRING, 'slug' => self::STRING, 'status' => self::STRING], ['id', 'title', 'slug']);
        $pageResult = ['page' => self::INTEGER, 'has_more' => ['type' => 'boolean']];

        return [
            'get-site-info' => [
                'label' => 'Get site information',
                'description' => 'Read the site title, public home URL, timezone and installed Etch version.',
                'output_schema' => self::object([
                    'title' => self::STRING,
                    'home_url' => self::STRING,
                    'timezone' => self::STRING,
                    'etch_version' => self::STRING,
                ]),
                'execute_callback' => [self::class, 'site'],
            ],
            'list-pages' => [
                'label' => 'List pages',
                'description' => 'List permitted pages, default published. Optional status includes drafts/private/trash/any; search and pagination are explicit. Password-protected pages remain excluded. Page size defaults to 20.',
                'input_schema' => self::object(['page' => self::PAGE, 'per_page' => self::PER_PAGE,
                    'status' => ['type' => 'string', 'enum' => ['publish', 'draft', 'pending', 'private', 'future', 'trash', 'any']],
                    'search' => ['type' => 'string', 'maxLength' => 200]], []) + ['default' => []],
                'output_schema' => self::object(['items' => self::items($pageItem)] + $pageResult),
                'execute_callback' => [self::class, 'pages'],
            ],
            'get-authoring-guide' => [
                'label' => 'Get Etch authoring guidance',
                'description' => 'Read authoring guidance for Etch 1.9.2 and its documented limitations.',
                'output_schema' => self::object(['guide' => self::STRING]),
                'execute_callback' => [self::class, 'guide'],
            ],
        ];
    }

    private static function object(array $properties, ?array $required = null): array
    {
        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => $required ?? array_keys($properties),
            'additionalProperties' => false,
        ];
    }

    private static function items(array $schema): array
    {
        return ['type' => 'array', 'items' => $schema];
    }

    public static function site(): array
    {
        return [
            'title' => wp_html_excerpt(get_bloginfo('name'), 200),
            'home_url' => home_url('/'),
            'timezone' => wp_timezone_string(),
            'etch_version' => Dependencies::etchVersion(),
        ];
    }

    public static function pages(mixed $input): array
    {
        $input = (array) $input;
        $page = (int) ($input['page'] ?? 1);
        $perPage = (int) ($input['per_page'] ?? 20);
        $query = new WP_Query([
            'post_type' => 'page',
            'post_status' => ($input['status'] ?? 'publish') === 'any' ? ['publish', 'draft', 'pending', 'private', 'future', 'trash'] : ($input['status'] ?? 'publish'),
            's' => $input['search'] ?? '',
            'has_password' => false,
            'orderby' => 'ID',
            'order' => 'ASC',
            'posts_per_page' => $perPage + 1,
            'offset' => ($page - 1) * $perPage,
            'no_found_rows' => true,
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ]);

        $items = [];
        $visible = array_values(array_filter(array_slice($query->posts, 0, $perPage), static fn(WP_Post $post): bool =>
            $post->post_password === '' && (self::isReadablePage($post) ||
                ($post->post_status === 'trash' && PageAbilities::canInspect(['id' => $post->ID])))));
        foreach (array_slice($visible, 0, $perPage) as $post) {
            $items[] = [
                'id' => $post->ID,
                'title' => wp_html_excerpt($post->post_title, 200),
                'slug' => $post->post_name,
                'status' => $post->post_status,
            ];
        }

        return ['items' => $items, 'page' => $page, 'has_more' => count($query->posts) > $perPage];
    }

    public static function guide(): array|WP_Error
    {
        $file = dirname(__DIR__) . '/skills/etch-authoring.md';
        $guide = is_readable($file) ? file_get_contents($file) : false;
        return $guide === false
            ? new WP_Error('etchwp_mcp_guide_missing', 'Reinstall the Etch WP MCP package to restore the guide.')
            : ['guide' => $guide];
    }
}
