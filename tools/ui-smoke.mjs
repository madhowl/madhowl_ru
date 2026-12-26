import { chromium } from 'playwright';

const baseUrl = (process.env.BASE_URL ?? 'http://127.0.0.1:8766').replace(/\/$/, '');
const email = process.env.ADMIN_EMAIL ?? 'admin@example.com';
const password = process.env.ADMIN_PASSWORD ?? 'Vj7#mQ2pLx9a';
const editorEmail = process.env.EDITOR_EMAIL ?? 'editor@example.com';
const editorPassword = process.env.EDITOR_PASSWORD ?? 'Vj7#mQ2pLx9a';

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

    const adminQuickActions = [
        '/admin/articles/create',
        '/admin/books/create',
        '/admin/pages/create',
        '/admin/media#upload',
        '/admin/tags/create',
        '/admin/categories/create',
        '/admin/audit',
        '/admin/system',
    ];

    check(
        'dashboard quick actions',
        dashboard.hrefs.length === adminQuickActions.length
            && adminQuickActions.every((href) => dashboard.hrefs.includes(href))
            && dashboard.ariaLabel === 'Быстрые действия',
        dashboard,
    );

    const dashboardSections = await page.evaluate(() => ({
        groups: Array.from(document.querySelectorAll('.stat-group-heading h2')).map((heading) => heading.textContent.trim()),
        media: Boolean(document.querySelector('#media-library')),
        system: Boolean(document.querySelector('#system-summary')),
        notFound: Boolean(document.querySelector('#not-found-summary')),
        redirects: Boolean(document.querySelector('#redirects-summary')),
        mediaLinks: Array.from(document.querySelectorAll('#media-library a')).map((link) => link.getAttribute('href')),
        attentionIndicator: Boolean(document.querySelector('#attentionIndicator')),
        attentionBadge: Boolean(document.querySelector('.admin-nav-badge')),
        refreshButton: Boolean(document.querySelector('#media-summary-refresh')),
    }));

    check(
        'dashboard grouped stats and admin widgets',
        dashboardSections.groups.join('|') === 'Контент|Аудитория|Структура'
            && dashboardSections.media
            && dashboardSections.system
            && dashboardSections.notFound
            && dashboardSections.redirects
            && dashboardSections.mediaLinks.includes('/admin/media?scope=covers&unused=1')
            && dashboardSections.mediaLinks.includes('/admin/media?tab=trash')
            && dashboardSections.mediaLinks.includes('/admin/media#upload')
            && dashboardSections.attentionIndicator
            && dashboardSections.attentionBadge
            && dashboardSections.refreshButton,
        dashboardSections,
    );

    const dashboardExtended = await page.evaluate(() => {
        const system = document.querySelector('#system-summary');
        const attention = document.querySelector('#attention');
        const systemText = system?.textContent ?? '';
        const dynamics = document.querySelector('#system-dynamics');
        const health = document.querySelector('#system-health');
        const healthItems = health?.querySelectorAll('.system-health-item').length ?? 0;
        const healthIndicator = document.querySelector('#systemHealthIndicator');
        return {
            hasDatabase: systemText.includes('База данных'),
            hasBackup: systemText.includes('Последний бэкап'),
            hasCron: systemText.includes('Cron-задачи'),
            hasPermissions: systemText.includes('Права на запись'),
            hasDynamics: Boolean(dynamics),
            hasDynamicsEmptyHint: (dynamics?.textContent ?? '').includes('php bin/system-check.php'),
            hasHealth: Boolean(health),
            healthItems,
            healthIndicator: Boolean(healthIndicator),
            healthIndicatorHref: healthIndicator?.getAttribute('href') ?? null,
            healthIndicatorCount: healthIndicator?.getAttribute('data-health-count') ?? null,
            healthIndicatorLevel: healthIndicator?.getAttribute('data-health-level') ?? null,
            hasClearCacheForm: Boolean(
                system?.querySelector('form[action="/admin/system/clear-cache"] input[name="_token"]'),
            ),
            hasClearCacheConfirm: Boolean(
                system?.querySelector('button[data-confirm*="Очистить весь кэш Twig"]'),
            ),
            attentionItems: attention?.querySelectorAll('.attention-item').length ?? 0,
            attentionActions: attention?.querySelectorAll('.attention-action').length ?? 0,
            attentionPostForms: attention?.querySelectorAll('form[method="post"] input[name="redirect"][value="/admin"]').length ?? 0,
            attentionTokens: attention?.querySelectorAll('form[method="post"] input[name="_token"]').length ?? 0,
            mediaRefreshForm: Boolean(
                document.querySelector('#media-library form[action="/admin/media/summary/refresh"] input[name="_token"]'),
            ),
            attentionIndicator: Boolean(document.querySelector('#attentionIndicator')),
            attentionIndicatorHref: document.querySelector('#attentionIndicator')?.getAttribute('href') ?? null,
            attentionIndicatorCount: document.querySelector('#attentionIndicator')?.getAttribute('data-attention-count') ?? null,
            navBadgeCount: document.querySelector('.admin-nav-badge')?.textContent.trim() ?? null,
        };
    });

    check(
        'dashboard extended system summary and attention actions',
        dashboardExtended.hasDatabase
            && dashboardExtended.hasBackup
            && dashboardExtended.hasCron
            && dashboardExtended.hasPermissions
            && dashboardExtended.hasDynamics
            && dashboardExtended.hasDynamicsEmptyHint
            && dashboardExtended.hasHealth
            && dashboardExtended.healthItems > 0
            && dashboardExtended.healthIndicator
            && dashboardExtended.healthIndicatorHref === '/admin#system-health'
            && dashboardExtended.healthIndicatorCount === String(dashboardExtended.healthItems)
            && ['warning', 'critical'].includes(dashboardExtended.healthIndicatorLevel)
            && dashboardExtended.hasClearCacheForm
            && dashboardExtended.hasClearCacheConfirm
            && dashboardExtended.attentionItems > 0
            && dashboardExtended.attentionActions >= dashboardExtended.attentionItems
            && dashboardExtended.attentionTokens === dashboardExtended.attentionPostForms
            && dashboardExtended.mediaRefreshForm
            && dashboardExtended.attentionIndicator
            && dashboardExtended.attentionIndicatorHref === '/admin#attention'
            && dashboardExtended.attentionIndicatorCount === String(dashboardExtended.attentionItems)
            && dashboardExtended.navBadgeCount === String(dashboardExtended.attentionItems),
        dashboardExtended,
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

    const mediaUploadAnchor = await page.evaluate(() => Boolean(document.querySelector('#upload')));
    check('media upload anchor', mediaUploadAnchor);

    await page.goto(`${baseUrl}/admin/media?scope=covers&unused=1`);
    await page.waitForSelector('#mediaGrid .media-card, #mediaEmpty:not([hidden])');
    const mediaUnused = await page.evaluate(() => ({
        coversActive: document.querySelector('#mediaTabCovers')?.getAttribute('aria-selected') === 'true',
        coversClass: document.querySelector('#mediaTabCovers')?.classList.contains('is-active') === true,
        unusedChecked: document.querySelector('#mediaUnusedOnly')?.checked === true,
    }));

    check(
        'media URL opens scope and unused filter',
        mediaUnused.coversActive && mediaUnused.coversClass && mediaUnused.unusedChecked,
        mediaUnused,
    );

    await page.goto(`${baseUrl}/admin/media?tab=trash`);
    await page.waitForSelector('#mediaTrashPanel:not([hidden])');
    const mediaTrash = await page.evaluate(() => ({
        trashActive: document.querySelector('#mediaTabTrash')?.getAttribute('aria-selected') === 'true',
        trashVisible: document.querySelector('#mediaTrashPanel')?.hidden === false,
        filesHidden: document.querySelector('#mediaGrid')?.hidden === true,
    }));

    check(
        'media URL opens trash tab',
        mediaTrash.trashActive && mediaTrash.trashVisible && mediaTrash.filesHidden,
        mediaTrash,
    );

    await page.goto(`${baseUrl}/admin/audit?action=article.update&page=2`);
    const audit = await page.evaluate(() => {
        const rows = Array.from(document.querySelectorAll('table tbody tr'));
        const selected = document.querySelector('select[name="action"] option:checked');
        const paginationHrefs = Array.from(document.querySelectorAll('.pagination-custom a')).map((link) => link.getAttribute('href'));
        const reset = Array.from(document.querySelectorAll('a')).find((link) => link.textContent.trim() === 'Сбросить');
        return {
            rows: rows.length,
            selected: selected?.value ?? null,
            totalText: document.querySelector('.panel-header-meta')?.textContent.trim() ?? '',
            paginationHrefs,
            resetHref: reset?.getAttribute('href') ?? null,
        };
    });

    check(
        'audit filter and pagination',
        audit.rows === 1
            && audit.selected === 'article.update'
            && audit.totalText.includes('31 записей')
            && audit.paginationHrefs.some((href) => href && href.includes('action=article.update') && href.includes('page=1'))
            && audit.resetHref === '/admin/audit',
        audit,
    );

    const editorContext = await browser.newContext();
    const editorPage = await editorContext.newPage();
    editorPage.on('pageerror', (error) => pageErrors.push(error.message));

    await editorPage.goto(`${baseUrl}/login`);
    await editorPage.fill('#email', editorEmail);
    await editorPage.fill('#password', editorPassword);
    await Promise.all([
        editorPage.waitForURL(/\/admin(?:[/?#]|$)/),
        editorPage.click('button[type="submit"]'),
    ]);

    const editorNav = await editorPage.evaluate(() => ({
        userRole: document.querySelector('.admin-user-role')?.textContent.trim() ?? '',
        hrefs: Array.from(document.querySelectorAll('.admin-nav a')).map((link) => link.getAttribute('href')),
    }));
    const editorHidden = ['/admin/users', '/admin/redirects', '/admin/settings', '/admin/system', '/admin/audit'];
    const editorVisible = ['/admin', '/admin/articles', '/admin/books', '/admin/media', '/admin/pages'];

    check(
        'editor navigation hides admin-only sections',
        editorNav.userRole === 'Редактор'
            && editorVisible.every((href) => editorNav.hrefs.includes(href))
            && editorHidden.every((href) => !editorNav.hrefs.includes(href)),
        editorNav,
    );

    const editorDashboard = await editorPage.evaluate(() => ({
        media: Boolean(document.querySelector('#media-library')),
        system: Boolean(document.querySelector('#system-summary')),
        systemDynamics: Boolean(document.querySelector('#system-dynamics')),
        systemHealth: Boolean(document.querySelector('#system-health')),
        systemHealthIndicator: Boolean(document.querySelector('#systemHealthIndicator')),
        notFound: Boolean(document.querySelector('#not-found-summary')),
        redirects: Boolean(document.querySelector('#redirects-summary')),
        quickHrefs: Array.from(document.querySelectorAll('.quick-actions a')).map((link) => link.getAttribute('href')),
        attentionIndicator: Boolean(document.querySelector('#attentionIndicator')),
        attentionBadge: Boolean(document.querySelector('.admin-nav-badge')),
    }));

    check(
        'editor dashboard hides admin widgets and actions',
        editorDashboard.media
            && !editorDashboard.system
            && !editorDashboard.systemDynamics
            && !editorDashboard.systemHealth
            && !editorDashboard.systemHealthIndicator
            && !editorDashboard.notFound
            && !editorDashboard.redirects
            && !editorDashboard.attentionIndicator
            && !editorDashboard.attentionBadge
            && editorDashboard.quickHrefs.includes('/admin/media#upload')
            && !editorDashboard.quickHrefs.includes('/admin/audit')
            && !editorDashboard.quickHrefs.includes('/admin/system'),
        editorDashboard,
    );

    const editorStatuses = {};
    for (const path of editorHidden) {
        const response = await editorPage.goto(`${baseUrl}${path}`);
        editorStatuses[path] = response?.status() ?? 0;
    }

    check(
        'editor gets 403 on admin-only sections',
        editorHidden.every((path) => editorStatuses[path] === 403),
        editorStatuses,
    );

    await editorPage.goto(`${baseUrl}/admin/articles`);
    const editorArticles = await editorPage.evaluate(() => ({
        foreignBadges: Array.from(document.querySelectorAll('.badge-custom'))
            .filter((badge) => badge.textContent.trim() === 'Чужой материал').length,
        bulkItems: document.querySelectorAll('[data-bulk-item]').length,
        editLinks: document.querySelectorAll('.row-actions a[href*="/edit"]').length,
    }));

    check(
        'editor sees foreign articles without actions',
        editorArticles.foreignBadges > 0
            && editorArticles.bulkItems === 0
            && editorArticles.editLinks === 0,
        editorArticles,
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
