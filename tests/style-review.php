<?php

// phpcs:disable PSR1.Files.SideEffects

declare(strict_types=1);

$_SERVER['HTTP_HOST'] = 'localhost';
require '/var/www/html/wp-load.php';
wp_set_current_user(1);
function reviewCheck(bool $ok, string $description): void
{
    if (!$ok) {
        throw new RuntimeException($description);
    }
    echo "PASS $description\n";
}
function reviewChange(array $operations): mixed
{
    $read = wp_get_ability('etchwp-mcp/inspect-styles')->execute(['collection' => 'styles', 'mode' => 'raw']);
    return wp_get_ability('etchwp-mcp/manage-styles')->execute(['collection' => 'styles', 'expected_revision' => $read['revision'], 'operations' => $operations]);
}
$old = get_option('etch_styles', false);
reviewCheck(!is_wp_error(reviewChange([['op' => 'create', 'id' => 'review-ref', 'fields' => ['selector' => '.review-ref', 'css' => 'display:block;']]])), 'Review fixture style created');
$post = wp_insert_post(['post_type' => 'page', 'post_status' => 'draft', 'post_content' => '<p>review-ref</p><div class="review-ref-long"></div>']);
$usage = wp_get_ability('etchwp-mcp/inspect-styles')->execute(['collection' => 'styles', 'mode' => 'usage', 'id' => 'review-ref']);
reviewCheck(!in_array($post, array_column($usage['items'], 'post_id'), true), 'Prose and class prefixes do not become confirmed references');
wp_update_post(['ID' => $post, 'post_content' => serialize_blocks([['blockName' => 'etch/element', 'attrs' => ['tag' => 'div', 'attributes' => ['class' => '{this.club_class}']], 'innerBlocks' => [], 'innerContent' => [], 'innerHTML' => '']])]);
$rename = ['op' => 'rename', 'id' => 'review-ref', 'fields' => ['selector' => '.review-ref-new']];
reviewCheck(is_wp_error(reviewChange([$rename])), 'Uncertain dynamic style references require acknowledgement');
$rename['acknowledge_uncertain_references'] = true;
reviewCheck(!is_wp_error(reviewChange([$rename])), 'Explicit acknowledgement permits uncertain-only selector rename');
wp_update_post(['ID' => $post, 'post_content' => serialize_blocks([['blockName' => 'etch/element', 'attrs' => ['styles' => ['review-ref']], 'innerBlocks' => [], 'innerContent' => [], 'innerHTML' => '']])]);
reviewCheck(is_wp_error(reviewChange([['op' => 'delete', 'id' => 'review-ref', 'acknowledge_uncertain_references' => true]])), 'Acknowledgement cannot override confirmed native style references');
wp_delete_post($post, true);
if ($old === false) {
    delete_option('etch_styles');
} else {
    update_option('etch_styles', $old);
}
