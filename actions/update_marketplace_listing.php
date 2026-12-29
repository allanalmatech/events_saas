<?php
require_once __DIR__ . '/_bootstrap.php';

action_require_post();
require_tenant_user();
require_permission('marketplace.edit');
enforce_tenant_lock_for_write();
enforceFeatureForCurrentTenant('has_marketplace', 'subscriptions');

/** Changes, hides or shows one of this business's own listings. */

$tenantId = (int) current_tenant_id();
$listingId = (int) post_str('listing_id', '0');
$fallback = 'modules/marketplace/index.php';
require_tenant_record('marketplace_catalogue', $listingId, 'ad', $fallback);
$active = post_str('is_active') === '1' ? 1 : 0;
if ($active && !(int) db_value('SELECT is_active FROM marketplace_catalogue WHERE id = ? AND tenant_id = ?', [$listingId, $tenantId])) {
    enforceLimitForCurrentTenant('max_marketplace_ads', (int) db_value('SELECT COUNT(*) FROM marketplace_catalogue WHERE tenant_id = ? AND is_active = 1', [$tenantId]), 'marketplace');
}

action_transaction(function () use ($tenantId, $listingId, $active): void {
    $title = text_limit(post_str('title'), 180);
    if ($title === '') {
        throw new RecordError('Give the ad a title.');
    }
    $fields = post_listing_fields();
    db_run(
        'UPDATE marketplace_catalogue SET title = ?, description = ?, availability_status = ?, is_active = ?, price = ?, min_quantity = ?, item_id = ?, service_id = ?, updated_at = NOW() WHERE id = ? AND tenant_id = ?',
        array_merge([$title, post_str('description'), text_limit(post_str('availability_status'), 80), $active], array_values($fields), [$listingId, $tenantId])
    );
}, $fallback);

audit_log('marketplace', 'edit', 'marketplace_catalogue', $listingId, null, ['is_active' => $active]);
flash('success', $active ? 'Ad updated.' : 'Ad saved and hidden from other businesses.');
action_redirect_back($fallback);
