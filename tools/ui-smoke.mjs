import { chromium } from 'playwright';

const baseUrl = (process.env.BASE_URL ?? 'http://127.0.0.1:8766').replace(/\/$/, '');
const email = process.env.ADMIN_EMAIL ?? 'admin@example.com';
const password = process.env.ADMIN_PASSWORD ?? 'Vj7#mQ2pLx9a';

const checks = [];
const pageErrors = [];

function check(name, ok, details = null) {
    checks.push({ name, ok: Boolean(ok), ...(ok || details === null ? {} : { details }) });
}

function containsAll(href, expected) {
    return expected.every((part) => href.includes(part));
}

const executablePath = process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE || undefined;
const browser = await chromium.launch({
    headless: true,
    ...(executablePath ? { executablePath } : {}),
});

try {
    const context = await browser.newContext();
    const page = await context.newPage();
    page.on('pageerror', (error) => pageErrors.push(error.message));

    await page.goto(`${baseUrl}/login`);
    await page.fill('#email', email);
    await page.fill('#password', password);
    await Promise.all([
        page.waitForURL(/\/admin(?:[/?#]|$)/),
        page.click('button[type="submit"]'),
    ]);

    check('dashboard login', page.url().includes('/admin'), page.url());

    const dashboard = await page.evaluate(() => {
        const links = Array.from(document.querySelectorAll('.quick-actions a'));
        const nav = document.querySelector('.quick-actions');
        return {
            texts: links.map((link) => link.textContent.trim()),
            hrefs: links.map((link) => link.getAttribute('href')),
            ariaLabel: nav?.getAttribute('aria-label') ?? null,
        };
    });

    check(
        'dashboard quick actions',
        dashboard.hrefs.length === 3
            && dashboard.hrefs.includes('/admin/articles/create')
            && dashboard.hrefs.includes('/admin/books/create')
            && dashboard.hrefs.includes('/admin/pages/create')
            && dashboard.ariaLabel === 'Быстрые действия',
        dashboard,
    );

    const focusInfo = await (async () => {
        let found = { activeClass: '', outlineStyle: 'none', outlineWidth: '0px' };
        for (let i = 0; i < 80; i += 1) {
            await page.keyboard.press('Tab');
            found = await page.evaluate(() => {
                const active = document.activeElement;
                const style = active ? getComputedStyle(active) : null;
                return {
                    activeClass: active?.className ?? '',
                    outlineStyle: style?.outlineStyle ?? 'none',
                    outlineWidth: style?.outlineWidth ?? '0px',
                };
            });
            if (found.activeClass.includes('quick-action-link')) {
                break;
            }
        }
        return found;
    })();

    check(
        'focus-visible quick action',
        focusInfo.activeClass.includes('quick-action-link')
            && focusInfo.outlineStyle !== 'none'
            && parseFloat(focusInfo.outlineWidth) >= 2,
        focusInfo,
    );

    await page.goto(`${baseUrl}/admin/articles?per_page=10&sort=title&dir=asc`);
    const articlesFilters = await page.evaluate(() => {
        const perPage = document.querySelector('select[name="per_page"]');
        const sort = document.querySelector('select[name="sort"]');
        const dir = document.querySelector('select[name="dir"]');
        const pages = Array.from(document.querySelectorAll('.pagination a')).map((link) => link.getAttribute('href'));
        return {
            perPage: perPage?.value ?? null,
            sort: sort?.value ?? null,
            dir: dir?.value ?? null,
            paginationSample: pages.slice(0, 3),
        };
    });

    const paginationKeepsQuery = articlesFilters.paginationSample.length === 0
        || articlesFilters.paginationSample.some((href) => href && containsAll(href, ['per_page=10', 'sort=title', 'dir=asc']));

    check(
        'articles filters and pagination URL',
        articlesFilters.perPage === '10'
            && articlesFilters.sort === 'title'
            && articlesFilters.dir === 'asc'
            && paginationKeepsQuery,
        articlesFilters,
    );

    await page.goto(`${baseUrl}/admin/articles?per_page=20&sort=title&dir=asc`);
    const itemCount = await page.locator('[data-bulk-item]').count();
    check('articles bulk items >= 3', itemCount >= 3, { itemCount });

    if (itemCount >= 3) {
        const items = page.locator('[data-bulk-item]');
        await items.nth(0).focus();
        await page.keyboard.press('Space');
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('Shift+Space');

        const bulk = await page.evaluate(() => {
            const checkboxes = Array.from(document.querySelectorAll('[data-bulk-item]'));
            const counter = document.querySelector('[data-bulk-count]');
            const live = counter?.closest('[aria-live]');
            return {
                checked: checkboxes.slice(0, 3).map((item) => item.checked),
                counter: counter?.textContent ?? null,
                ariaLive: live?.getAttribute('aria-live') ?? null,
            };
        });

        check(
            'keyboard bulk selection',
            bulk.checked.every(Boolean) && bulk.counter === '3' && bulk.ariaLive === 'polite',
            bulk,
        );
    }

    const dialogMessages = [];
    page.on('dialog', async (dialog) => {
        dialogMessages.push(dialog.message());
        if (dialogMessages.length === 1) {
            await dialog.dismiss();
        } else {
            await dialog.accept();
        }
    });

    await page.goto(`${baseUrl}/admin/articles?per_page=20&sort=title&dir=asc`);
    await page.click('button.bulk-btn.is-danger');
    await page.waitForTimeout(150);

    check(
        'data-confirm dialog cancel',
        dialogMessages.length === 1 && dialogMessages[0].includes('Переместить выбранные статьи в корзину?'),
        { dialogMessages },
    );

    await page.click('button.bulk-btn.is-danger');
    await Promise.all([
        page.waitForLoadState('networkidle'),
        page.waitForURL(/\/admin\/articles/),
    ]);

    const flash = await page.evaluate(() => {
        const alert = document.querySelector('.alert-danger');
        const live = alert?.closest('[aria-live]');
        return {
            present: Boolean(alert),
            text: alert?.textContent.trim() ?? '',
            role: alert?.getAttribute('role') ?? null,
            ariaLive: live?.getAttribute('aria-live') ?? null,
            ariaAtomic: live?.getAttribute('aria-atomic') ?? null,
        };
    });

    check(
        'empty bulk danger flash',
        flash.present
            && flash.text.includes('Выберите статьи для массового действия.')
            && flash.role === 'alert'
            && flash.ariaLive === 'polite'
            && flash.ariaAtomic === 'true',
        flash,
    );

    await page.goto(`${baseUrl}/admin/media`);
    const media = await page.evaluate(() => {
        const scripts = Array.from(document.scripts)
            .map((script) => script.getAttribute('src') ?? '')
            .filter(Boolean);
        return {
            adminConfirm: typeof window.adminConfirm,
            scripts,
        };
    });

    const confirmIndex = media.scripts.findIndex((src) => src.includes('confirm-actions.js'));
    const mediaIndex = media.scripts.findIndex((src) => src.includes('media-manager.js'));

    check(
        'media adminConfirm and script order',
        media.adminConfirm === 'function' && confirmIndex !== -1 && mediaIndex > confirmIndex,
        media,
    );

    check('no page errors', pageErrors.length === 0, pageErrors);
} finally {
    await browser.close();
}

const failed = checks.filter((item) => !item.ok);
const result = {
    ok: failed.length === 0,
    passed: checks.length - failed.length,
    failed: failed.length,
    checks,
};

console.log(JSON.stringify(result));

if (failed.length > 0) {
    process.exit(1);
}
