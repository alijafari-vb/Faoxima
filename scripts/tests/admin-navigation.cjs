// Run against a test panel with an administrator's Playwright storage state.
const assert = require('node:assert/strict');
const { chromium } = require('playwright');

async function run() {
    const { FAOXIMA_TEST_PANEL_URL: baseURL, FAOXIMA_TEST_PANEL_STATE: storageState } = process.env;
    assert.ok(baseURL && storageState, 'Set FAOXIMA_TEST_PANEL_URL (ending in /panel/) and FAOXIMA_TEST_PANEL_STATE.');
    const browser = await chromium.launch({executablePath: process.env.CHROMIUM_BIN || undefined});
    try {
        const page = await browser.newPage({baseURL, storageState, viewport: {width: 1280, height: 900}});
        const nav = page.locator('#panel-sidebar');
        const main = page.locator('#main-content');
        const group = name => nav.locator('summary').filter({hasText: name});
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));

        await page.goto('workspace.php');
        await group('مالی و پرداخت').click();
        assert.ok(await nav.locator('.panel-nav-children a[href="receipts.php"]').isVisible());
        await group('فروش و اشتراک‌ها').focus();
        await page.keyboard.press('Enter');
        assert.equal(await nav.locator('details[open]').count(), 1);
        assert.ok(await nav.locator('.panel-nav-children a[href="subscriptions.php"]').isVisible());

        const filter = main.getByRole('searchbox');
        await filter.fill('كد تخفیف');
        assert.equal(await main.locator('[data-tool-group]:visible').count(), 1);
        const pin = main.locator('[data-favorite="discounts.php"]');
        const initial = await pin.getAttribute('aria-pressed') === 'true';
        await pin.click();
        await page.reload();
        assert.equal(await nav.locator('.panel-favorites a[href="discounts.php"]').count(), initial ? 0 : 1);
        await filter.fill('تخفیف');
        await pin.click();
        await filter.fill('no-such-tool-12345');
        assert.equal(await main.locator('[data-tool-group]:visible').count(), 0);

        await page.setViewportSize({width: 375, height: 812});
        await page.goto('settings.php?section=app');
        const toggle = page.locator('#panel-menu-toggle');
        await toggle.click();
        assert.equal(await nav.getAttribute('aria-modal'), 'true');
        assert.equal(await nav.locator('details[open] a[aria-current="page"]').getAttribute('href'), 'settings.php');
        await nav.locator('[data-close-menu]').focus();
        await page.keyboard.press('Shift+Tab');
        assert.equal(await page.evaluate(() => document.activeElement.tagName), 'A');
        await page.keyboard.press('Tab');
        assert.ok(await nav.locator('[data-close-menu]').evaluate(node => node === document.activeElement));
        await page.keyboard.press('Escape');
        assert.ok(await toggle.evaluate(node => node === document.activeElement));
        for (const section of ['settings.php?section=app', 'finance.php?section=payments']) {
            await page.goto(section);
            const selector = main.locator('.panel-section-switch');
            assert.equal(await selector.evaluate(el => el.open), false);
            await selector.locator('summary').click();
            assert.ok(await selector.locator('a[aria-current="page"]').isVisible());
        }
        assert.deepEqual(errors, []);
        console.log('Admin submenus, tool search, persistent favorites, keyboard drawer and mobile settings passed.');
    } finally {
        await browser.close();
    }
}

run().catch(error => { console.error(error); process.exitCode = 1; });
