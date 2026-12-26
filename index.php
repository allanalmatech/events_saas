<?php
$configFile = __DIR__ . '/includes/config.php';
$lockFile = __DIR__ . '/storage/install.lock';

if (!file_exists($configFile) && !file_exists($lockFile)) {
    header('Location: setup.php');
    exit;
}

require_once __DIR__ . '/includes/functions.php';

if (auth_check()) {
    redirect('dashboard.php');
}


$plans = [];
if ($mysqli = db_try()) {
    $result = $mysqli->query('SELECT * FROM subscription_plans WHERE status = "active" ORDER BY price_monthly, id');
    $plans = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
}

$planPoints = function (array $plan): array {
    $limit = function ($max, string $some, string $unlimited): string {
        return $max === null ? $unlimited : number_format((int) $max) . ' ' . $some;
    };
    $points = [
        $limit($plan['max_users'], 'staff accounts', 'Unlimited staff accounts'),
        $limit($plan['max_events_per_month'], 'events a month', 'Unlimited events'),
        $limit($plan['max_items'], 'stock items', 'Unlimited stock items'),
    ];
    foreach (['has_calendar' => 'Bookings calendar', 'has_marketplace' => 'Marketplace', 'has_internal_messaging' => 'Messages to other businesses', 'has_advanced_reports' => 'Advanced reports'] as $flag => $label) {
        if (!empty($plan[$flag])) {
            $points[] = $label;
        }
    }
    return $points;
};

$supportEmail = trim((string) platform_setting('support_email', ''));
$supportPhone = trim((string) platform_setting('support_phone', ''));
$signIn = app_url('login.php');
$register = app_url('register.php');

$pageTitle = platform_saas_name();
$metaDescription = 'Bookings, stock, invoices and hiring between providers, in one account for your events business.';
include __DIR__ . '/templates/public_header.php';
?>
<header class="site-header wrap">
    <a class="site-name" href="<?php echo e(app_url('index.php')); ?>"><?php echo e($saasName); ?></a>
    <nav class="site-nav" aria-label="Page sections">
        <a href="#how">How it works</a>
        <a href="#marketplace">Marketplace</a>
        <a href="#privacy">Privacy</a>
        <?php if ($plans): ?><a href="#pricing">Pricing</a><?php endif; ?>
    </nav>
    <a class="button button-secondary" href="<?php echo e($signIn); ?>">Sign in</a>
</header>

<main id="main" tabindex="-1">
    <section class="hero">
        <img src="<?php echo e(asset_url('assets/img/hero-reception.webp')); ?>" alt="" width="1600" height="1000" fetchpriority="high">
        <div class="wrap">
            <h1>Every chair, cake and shilling accounted for</h1>
            <p>Take bookings, track what leaves your store, invoice the client, and hire from other providers when you run short. One account for your whole events business.</p>
            <div class="actions">
                <a class="button" href="<?php echo e($register); ?>">Create a business account</a>
                <a class="button button-secondary" href="#how">See how it works</a>
            </div>
        </div>
    </section>

    <section class="wrap band job" id="how">
        <div>
            <h2>One job sheet, from booking to balance</h2>
            <p class="soft">Everything about an event stays on one record, so you never rebuild the story from notebooks and chat messages.</p>
            <ol class="steps">
                <li><h3>Book the date</h3><p class="soft">Customer, venue and notes go in one place your team can open.</p></li>
                <li><h3>Set aside the stock</h3><p class="soft">Items are checked against what you already promised for that day.</p></li>
                <li><h3>Count it back in</h3><p class="soft">Mark what came back, and record shortages against the person responsible.</p></li>
                <li><h3>Collect the balance</h3><p class="soft">Each invoice shows what is paid and what is still owed.</p></li>
            </ol>
        </div>
        <figure class="sheet">
            <figcaption><span class="soft">Example job</span><strong>Garden wedding, Entebbe</strong><span class="soft">200 guests</span></figcaption>
            <dl>
                <?php foreach (['200 chairs' => 400000, '2 tents, 100-seater' => 700000, 'Decoration' => 1200000, 'Three-tier cake' => 450000] as $line => $amount): ?>
                    <div><dt><?php echo e($line); ?></dt><dd><?php echo e(APP_CURRENCY . ' ' . number_format($amount)); ?></dd></div>
                <?php endforeach; ?>
            </dl>
            <dl class="totals">
                <div><dt>Total</dt><dd>2,750,000</dd></div>
                <div class="paid"><dt>Paid</dt><dd>1,500,000</dd></div>
                <div class="owed"><dt>Balance</dt><dd>1,250,000</dd></div>
            </dl>
        </figure>
    </section>

    <section class="low" id="marketplace">
        <div class="wrap band hire">
            <img src="<?php echo e(asset_url('assets/img/folding-chairs.webp')); ?>" alt="Rows of white folding chairs set out on grass for an outdoor event" width="1100" height="806" loading="lazy">
            <div>
                <h2>Short of chairs? Hire them from another provider</h2>
                <p class="soft">List what you rent out or the services you offer. When a job is bigger than your store, find a business that has what you need and message them directly.</p>
                <p class="soft">Items you source from others are listed separately on the job, so you know what goes back to its owner.</p>
            </div>
        </div>
    </section>

    <section class="wrap band" id="privacy">
        <h2>Your books stay yours</h2>
        <p class="soft lead">Many businesses share this platform, and each one works in its own space. Other businesses see only what you choose to publish.</p>
        <div class="visibility">
            <div class="mine">
                <h3>Only your team can open</h3>
                <ul>
                    <li>Customers and their contacts</li>
                    <li>Bookings and event details</li>
                    <li>Invoices and receipts</li>
                    <li>Payments and balances</li>
                    <li>Stock and suppliers</li>
                    <li>Staff, roles and activity log</li>
                </ul>
            </div>
            <div class="shared">
                <h3>Other businesses can see</h3>
                <ul>
                    <li>Listings you publish</li>
                    <li>Your public profile, if you turn it on</li>
                    <li>Messages you send them</li>
                </ul>
            </div>
        </div>
    </section>

    <?php if ($plans): ?>
        <section class="low" id="pricing">
            <div class="wrap band">
                <h2>Pricing</h2>
                <p class="soft lead">New accounts start with a 14-day trial of the <?php echo e($plans[0]['plan_name']); ?> plan.</p>
                <div class="plans">
                    <?php foreach ($plans as $plan): ?>
                        <article>
                            <h3><?php echo e($plan['plan_name']); ?></h3>
                            <p class="price"><?php echo e(APP_CURRENCY . ' ' . number_format((float) $plan['price_monthly'])); ?></p>
                            <p class="soft">per month</p>
                            <ul><?php foreach ($planPoints($plan) as $point): ?><li><?php echo e($point); ?></li><?php endforeach; ?></ul>
                        </article>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>
    <?php endif; ?>

    <section class="wrap closing">
        <h2>Put your next event on a proper job sheet</h2>
        <a class="button" href="<?php echo e($register); ?>">Create a business account</a>
    </section>
</main>

<footer class="site-footer">
    <div class="wrap">
        <span><?php echo e($saasName); ?></span>
        <?php if ($supportEmail !== ''): ?><a href="mailto:<?php echo e($supportEmail); ?>"><?php echo e($supportEmail); ?></a><?php endif; ?>
        <?php if ($supportPhone !== ''): ?><a href="tel:<?php echo e(preg_replace('/[^0-9+]/', '', $supportPhone)); ?>"><?php echo e($supportPhone); ?></a><?php endif; ?>
        <button class="link-button" type="button" data-a11y-open>Accessibility options</button>
        <a href="<?php echo e($signIn); ?>">Sign in</a>
    </div>
</footer>
<?php include __DIR__ . '/templates/public_footer.php'; ?>
