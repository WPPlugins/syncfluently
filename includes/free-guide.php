<?php
if (!defined('ABSPATH')) exit;
function fcpf_free_guide(): void {
    $steps = [
        ['Prepare your website','Use a single-site WordPress installation with PHP 8.0 or later, WordPress 6.5 or later, HTTPS and FluentCart activated. Configure your payment gateway, store address, taxes and checkout before accepting orders.',''],
        ['Connect your Printful store','Open Connection, select Connect Printful, sign in if prompted, choose the intended store and accept the requested permissions. To switch accounts, sign out on Printful first. Avoid connecting the same Printful store to two active websites.','fcpf-connection'],
        ['Verify currency','Check the Printful and FluentCart currency cards. Resolve any mismatch before importing or synchronizing prices.','fcpf-connection'],
        ['Synchronize webhooks','Select Sync Webhooks. Configured means registration succeeded; check Tools / Health for the last received event after store activity.','fcpf-connection'],
        ['Create and import products','Create products in your selected Printful store. Refresh Products, then import individual products or use the bulk import / sync action. Review images, variants, prices and mapping status in FluentCart.','fcpf-free-products'],
        ['Review shipping and checkout','Enable Standard, Express, DDP or unconditional Free Shipping in Settings, or turn all four services off to use FluentCart customer shipping. Live services depend on destination and product eligibility. Free Shipping means you pay the supplier shipping cost. Test each enabled service, address validation and shipping amounts before accepting live orders.','fcpf-free-settings'],
        ['Review customer tracking','Order Tracking is available in FluentCart My Account. Use Customer Account & Appearance to enable custom colours, or leave the switch off for standard styling.','fcpf-free-settings'],
        ['Test fulfillment','Use a controlled test store and order. Test-mode orders are not sent to production. Live-mode paid mapped orders are submitted automatically and may incur real Printful charges. Only use a deliberately authorized live order to verify fulfillment and tracking.','fcpf-free-orders'],
        ['Monitor store health','Review mapping issues, scheduled submissions, WP-Cron and webhook activity. Check Logs for errors; investigate before retrying failed orders.','fcpf-free-tools'],
        ['Maintain your integration','Set automatic log and detached-audit retention in Tools / Health or keep records indefinitely. Review eligible obsolete order data manually. Products referenced by orders are protected from removal. Back up your site before updates. Keep WordPress and FluentCart current, and test changes on staging before applying them to a live store.','fcpf-free-tools'],
    ];
    echo '<section class="fcpf-card"><div class="fcpf-section-kicker">Getting started</div><h2>From connection to your first order</h2><p>Follow these steps in order. Return to this guide whenever you need help.</p></section><div class="fcpf-grid fcpf-guide-grid">';
    foreach ($steps as $i=>$step) {
        echo '<section class="fcpf-card"><div class="fcpf-section-kicker">Step '.esc_html((string)($i+1)).'</div><h2>'.esc_html($step[0]).'</h2><p>'.esc_html($step[1]).'</p>';
        if ($step[2]) echo '<a class="button" href="'.esc_url(admin_url('admin.php?page='.$step[2])).'">'.esc_html(fcpf_free_sections()[$step[2]]).'</a>';
        echo '</section>';
    }
    echo '</div><section class="fcpf-card"><h2>Product Import &amp; API Rate Limits</h2><p>Printful generally allows 120 API requests per minute per store; some endpoints have lower limits. One product may require several requests. SyncFluently processes products in small steps and skips unchanged imports. A temporary cooldown is normal: leave the page open for automatic continuation. If interrupted, reopen Products and click Import / Sync Printful Products to resume saved work. Refresh Products retrieves the catalog; it does not itself resume imports. Review failed items and Technical Logs before retrying. There is no fixed product-count limit imposed by SyncFluently, but large catalogs may take considerable time.</p><p><a href="https://developers.printful.com/docs/">Printful API documentation</a></p></section><section class="fcpf-card"><h2>Need help?</h2><p>Visit the <a href="https://printfluently.com/how-it-works/">Printfluently website</a> for resources and tutorials.</p></section>';
}
function fcpf_free_upgrade(): void {
    $features = [
        ['dashicons-chart-line','Sales & promotions','Global Sales, Flex campaigns, scheduled promotions, product exclusions and automatic price restoration.'],
        ['dashicons-admin-generic','Product control','Pricing and compare-price overrides, image and content synchronization locks, and a dedicated out-of-stock dashboard.'],
        ['dashicons-clock','Fulfillment oversight','Create timed or manual holds for new orders and manage advanced fulfillment workflows.'],
        ['dashicons-groups','Customer service','Manage cancellation and refund requests and help returning customers reorder with Buy Again.'],
        ['dashicons-location-alt','Advanced shipping','Offer free shipping based on order value or quantity, and configure custom shipping rates.'],
        ['dashicons-admin-tools','Store administration','Additional staff and operational shortcodes and a dark administration theme.'],
    ];
    echo '<section class="fcpf-card fcpf-pro-hero">
        <div class="fcpf-section-kicker">A product of SyncFluently</div>
        <h2>Professional tools for growing stores.</h2>
        <p>Printfluently Professional brings advanced merchant tools together in a separately distributed plugin.</p>
        <div class="fcpf-pro-actions">
            <a class="button button-primary" href="'.esc_url('https://printfluently.com/get-the-plugin/').'">Explore Professional</a>
            <a class="button fcpf-pro-secondary" href="'.esc_url('https://printfluently.com/how-it-works/').'">See how it works</a>
        </div>
    </section>';
    echo '<section class="fcpf-card fcpf-pro-core">
        <span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
        <div><h2>SyncFluently is complete on its own</h2>
        <p>Your free connector includes store connection, product imports, shipping options (including native FluentCart shipping), automated paid-order fulfillment, customer tracking, health monitoring and configurable data retention. No paid license or upgrade is required.</p></div>
    </section>';
    echo '<section class="fcpf-card fcpf-pro-features"><h2>Additional tools in Printfluently Pro</h2><div class="fcpf-pro-feature-grid">';
    foreach ($features as $feature) {
        echo '<article class="fcpf-pro-feature">
            <span class="dashicons '.esc_attr($feature[0]).'" aria-hidden="true"></span>
            <h3>'.esc_html($feature[1]).'</h3>
            <p>'.esc_html($feature[2]).'</p>
        </article>';
    }
    echo '</div></section>';
    echo '<section class="fcpf-card fcpf-pro-migration">
        <h2>Switching editions safely</h2>
        <ol>
            <li>Back up your database and files. Pause checkout and finish active fulfillment requests; resolve held orders. SyncFluently can recover existing ordinary holds and mark orders for manual handling; it does not create new timed holds.</li>
            <li>Deactivate SyncFluently without disconnecting Printful or deleting stored data.</li>
            <li>Install Professional separately, and verify your connection, mappings, settings and order history on staging before reopening checkout.</li>
        </ol>
        <p><strong>Never run both editions at the same time.</strong></p>
    </section>';
}
