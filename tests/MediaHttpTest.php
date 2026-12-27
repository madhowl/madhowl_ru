<?php

declare(strict_types=1);

namespace Tests;

use App\Controllers\Admin\MediaController;
use App\Core\Csrf;
use App\Core\Flash;
use App\Core\LoginThrottle;
use App\Core\Schema;
use App\Core\Session;
use App\Http\Middleware\AuthMiddleware;
use App\Http\Middleware\CsrfMiddleware;
use App\Models\Article;
use App\Models\User;
use App\Repositories\ArticleRepository;
use App\Repositories\BookRepository;
use App\Repositories\UserRepository;
use App\Services\AuthService;
use App\Services\CoverImageService;
use App\Services\ImageOptimizationService;
use App\Services\MediaLibrarySummaryService;
use App\Services\MediaManagerService;
use App\Services\MediaMetadataService;
use App\Services\MediaReferenceService;
use App\Services\MediaThumbnailService;
use App\Services\MediaTrashService;
use App\Views\FrontView;
use Illuminate\Database\Capsule\Manager as Capsule;
use Laminas\Diactoros\ServerRequest;
use Laminas\Diactoros\UploadedFile;
use League\Route\Http\Exception\ForbiddenException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

final class MediaHttpTest extends TestCase
{
    private string $projectDir;
    private string $throttleDir;
    private Session $session;
    private Csrf $csrf;
    private UserRepository $users;
    private MediaManagerService $manager;
    private MediaReferenceService $references;
    private MediaTrashService $trash;
    private MediaLibrarySummaryService $summary;
    private int $userId;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/mvc-media-http-' . bin2hex(random_bytes(6));
        $this->throttleDir = sys_get_temp_dir() . '/mvc-media-throttle-' . bin2hex(random_bytes(6));

        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        Schema::create($capsule, true);

        $_SESSION = [];

        $this->users = new UserRepository();
        $user = new User([
            'name' => 'Администратор',
            'email' => 'admin@example.com',
            'password_hash' => password_hash('secret123', PASSWORD_DEFAULT),
        ]);
        $this->users->save($user);
        $this->userId = (int) $user->id;

        $this->session = new Session();
        $this->csrf = new Csrf($this->session);

        $thumbnails = new MediaThumbnailService($this->projectDir);
        $trash = new MediaTrashService($this->projectDir, $thumbnails);
        $this->manager = new MediaManagerService(
            $this->projectDir,
            new CoverImageService($this->projectDir, $thumbnails, new ImageOptimizationService()),
            $thumbnails,
            $trash,
            new MediaMetadataService($this->projectDir),
            new ImageOptimizationService()
        );
        $this->references = new MediaReferenceService(new ArticleRepository(), new BookRepository());
        $this->trash = $trash;
        mkdir($this->projectDir . '/storage/cache', 0o775, true);
        $this->summary = new MediaLibrarySummaryService(
            $this->manager,
            $this->references,
            $this->trash,
            $this->projectDir . '/storage/cache',
        );
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDir);
        $this->removeDirectory($this->throttleDir);
        $_SESSION = [];
    }

    public function testUnauthenticatedRequestIsRedirectedToLogin(): void
    {
        $response = $this->request('GET', '/admin/media/items', 'items', ['scope' => 'editor'], [], false);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame(
            '/login?redirect=' . rawurlencode('/admin/media/items'),
            $response->getHeaderLine('Location')
        );
    }

    public function testPostWithoutCsrfTokenIsForbidden(): void
    {
        $this->expectException(ForbiddenException::class);

        $request = new ServerRequest(
            method: 'POST',
            uri: '/admin/media/folders',
            parsedBody: ['scope' => 'editor', 'name' => 'NoCsrf'],
        );

        $this->dispatch(
            static fn(MediaController $controller, ServerRequestInterface $req): ResponseInterface => $controller->createFolder($req),
            $request,
            true
        );
    }

    public function testFormTokenAndHeaderTokenAreAccepted(): void
    {
        $token = $this->csrf->token();
        $request = new ServerRequest(
            method: 'POST',
            uri: '/admin/media/folders',
            parsedBody: ['_token' => $token, 'scope' => 'editor', 'path' => '', 'name' => 'ByForm'],
        );

        $response = $this->dispatch(
            static fn(MediaController $controller, ServerRequestInterface $req): ResponseInterface => $controller->createFolder($req),
            $request,
            true
        );

        self::assertSame(201, $response->getStatusCode());
        self::assertDirectoryExists($this->projectDir . '/public/uploads/editor/ByForm');

        $response = $this->post(
            'createFolder',
            ['scope' => 'editor', 'path' => '', 'name' => 'ByHeader']
        );

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(['name' => 'ByHeader', 'path' => 'ByHeader', 'empty' => true], $this->json($response)['folder'] ?? null);
    }

    public function testItemsListReturnsJsonWithUsageAndPagination(): void
    {
        $first = $this->placeImage('uploads/editor/alpha.png', 1200, 600);
        $second = $this->placeImage('uploads/editor/beta.png', 640, 320);
        $this->saveArticle('used', '<img src="/' . $first . '" alt="">');

        $response = $this->get('items', [
            'scope' => 'editor',
            'sort' => 'name',
            'dir' => 'asc',
            'page' => 1,
            'per_page' => 1,
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('application/json', $response->getHeaderLine('Content-Type'));

        $data = $this->json($response);

        self::assertSame('editor', $data['scope']);
        self::assertSame('', $data['path']);
        self::assertSame(2, $data['total']);
        self::assertSame(1, $data['page']);
        self::assertSame(1, $data['per_page']);
        self::assertTrue($data['has_more']);
        self::assertCount(1, $data['items']);

        $item = $data['items'][0];

        self::assertSame('alpha.png', $item['name']);
        self::assertSame('/' . $first, $item['url']);
        self::assertStringStartsWith('/uploads/thumbs/editor/alpha.png.webp?v=', $item['thumb_url']);
        self::assertStringStartsWith('/uploads/thumbs/editor/alpha.png@2x.webp?v=', $item['thumb_url_2x']);
        self::assertSame(1, $item['usages']);

        $pageTwo = $this->json($this->get('items', [
            'scope' => 'editor',
            'sort' => 'name',
            'dir' => 'asc',
            'page' => 2,
            'per_page' => 1,
        ]));

        self::assertFalse($pageTwo['has_more']);
        self::assertSame($second, $pageTwo['items'][0]['path']);
        self::assertSame(0, $pageTwo['items'][0]['usages']);

        $unused = $this->json($this->get('items', ['scope' => 'editor', 'unused' => '1']));

        self::assertSame(1, $unused['total']);
        self::assertSame($second, $unused['items'][0]['path']);

        $invalid = $this->get('items', ['scope' => 'editor', 'path' => '../escape']);

        self::assertSame(422, $invalid->getStatusCode());
        self::assertArrayHasKey('error', $this->json($invalid));
    }

    public function testUploadEndpointStoresFileAndRejectsInvalidPayload(): void
    {
        $source = $this->imageFile('upload-source.png', 800, 600);
        $uploaded = new UploadedFile($source, (int) filesize($source), UPLOAD_ERR_OK, 'source.png', 'image/png');

        $response = $this->post(
            'upload',
            ['scope' => 'editor', 'path' => ''],
            ['file' => $uploaded]
        );

        self::assertSame(201, $response->getStatusCode());
        $data = $this->json($response);

        self::assertStringStartsWith('uploads/editor/', $data['item']['path']);
        self::assertSame(800, $data['item']['width']);
        self::assertSame(600, $data['item']['height']);
        self::assertFileExists($this->projectDir . '/public/' . $data['item']['path']);

        $note = $this->projectDir . '/note.txt';
        file_put_contents($note, 'not an image');
        $invalidFile = new UploadedFile($note, 12, UPLOAD_ERR_OK, 'note.txt', 'text/plain');
        $invalid = $this->post('upload', ['scope' => 'editor'], ['file' => $invalidFile]);

        self::assertSame(422, $invalid->getStatusCode());
        self::assertSame(
            'Поддерживаются изображения JPEG, PNG и WebP.',
            $this->json($invalid)['error'] ?? null
        );
    }

    public function testUploadOptimizesLargeImageAndRejectsOversizedFile(): void
    {
        $source = $this->noisyImageFile('noisy-upload.png', 800, 600);
        self::assertGreaterThan(ImageOptimizationService::EDITOR_MAX_OUTPUT_BYTES, filesize($source));
        $uploaded = new UploadedFile($source, (int) filesize($source), UPLOAD_ERR_OK, 'noisy-upload.png', 'image/png');

        $response = $this->post(
            'upload',
            ['scope' => 'editor', 'path' => ''],
            ['file' => $uploaded]
        );

        self::assertSame(201, $response->getStatusCode());
        $item = $this->json($response)['item'] ?? [];
        self::assertIsArray($item);
        self::assertStringStartsWith('uploads/editor/', $item['path'] ?? '');
        self::assertStringEndsWith('.webp', $item['path'] ?? '');
        self::assertSame(800, $item['width'] ?? null);
        self::assertSame(600, $item['height'] ?? null);
        self::assertLessThanOrEqual(ImageOptimizationService::EDITOR_MAX_OUTPUT_BYTES, $item['size'] ?? PHP_INT_MAX);
        self::assertFileExists($this->projectDir . '/public/' . $item['path']);
        $size = getimagesize($this->projectDir . '/public/' . $item['path']);
        self::assertIsArray($size);
        self::assertSame(IMAGETYPE_WEBP, $size[2]);

        $smallSource = $this->imageFile('small-source.png', 80, 60);
        $tooBig = new UploadedFile($smallSource, 6 * 1024 * 1024, UPLOAD_ERR_OK, 'big.png', 'image/png');
        $rejected = $this->post('upload', ['scope' => 'editor'], ['file' => $tooBig]);

        self::assertSame(422, $rejected->getStatusCode());
        self::assertSame(
            'Размер изображения не должен превышать 5 МБ.',
            $this->json($rejected)['error'] ?? null
        );
    }

    public function testMediaMutationsInvalidateSummaryCacheAndRefreshEndpointClearsIt(): void
    {
        $cachePath = $this->projectDir . '/storage/cache/media-library-summary.json';
        self::assertSame(0, $this->summary->summary()['files']);
        self::assertFileExists($cachePath);

        $source = $this->imageFile('summary-upload-source.png', 320, 200);
        $uploaded = new UploadedFile($source, (int) filesize($source), UPLOAD_ERR_OK, 'summary-upload.png', 'image/png');
        $response = $this->post('upload', ['scope' => 'editor', 'path' => ''], ['file' => $uploaded]);

        self::assertSame(201, $response->getStatusCode());
        self::assertFileDoesNotExist($cachePath);
        $uploadedPath = (string) ($this->json($response)['item']['path'] ?? '');
        self::assertNotSame('', $uploadedPath);

        self::assertSame(1, $this->summary->summary()['files']);
        self::assertFileExists($cachePath);

        $refresh = $this->post('refreshSummary');
        self::assertSame(302, $refresh->getStatusCode());
        self::assertSame('/admin#media-library', $refresh->getHeaderLine('Location'));
        self::assertFileDoesNotExist($cachePath);
        $flash = (new Flash($this->session))->pull();
        self::assertSame('success', $flash[0]['type'] ?? null);
        self::assertSame('Сводка медиатеки обновлена.', $flash[0]['message'] ?? null);

        self::assertSame(1, $this->summary->summary()['files']);
        self::assertFileExists($cachePath);
        $deleted = $this->post('deleteFile', ['scope' => 'editor', 'path' => $uploadedPath]);
        self::assertSame(200, $deleted->getStatusCode());
        self::assertFileDoesNotExist($cachePath);
    }

    public function testDeleteRejectsUsedFileAndSupportsTrashFlow(): void
    {
        $used = $this->placeImage('uploads/editor/used.png', 640, 320);
        $unused = $this->placeImage('uploads/editor/unused.png', 640, 320);
        $this->saveArticle('with-image', '<img src="/' . $used . '" alt="">');

        $blocked = $this->post('deleteFile', ['scope' => 'editor', 'path' => $used]);

        self::assertSame(422, $blocked->getStatusCode());
        self::assertSame(
            'Файл используется в 1 материале. Сначала удалите его из материалов.',
            $this->json($blocked)['error'] ?? null
        );
        self::assertFileExists($this->projectDir . '/public/' . $used);

        $deleted = $this->post('deleteFile', ['scope' => 'editor', 'path' => $unused]);

        self::assertSame(200, $deleted->getStatusCode());
        self::assertSame(['deleted' => true, 'trashed' => true], $this->json($deleted));
        self::assertFileDoesNotExist($this->projectDir . '/public/' . $unused);

        $trash = $this->json($this->get('trash'));

        self::assertSame(1, $trash['total']);
        self::assertSame(7, $trash['ttl_days']);
        $entry = $trash['items'][0];

        self::assertSame($unused, $entry['path']);
        self::assertNotNull($entry['thumb_url']);

        $thumbnail = $this->request(
            'GET',
            '/admin/media/trash/thumbnail',
            'trashThumbnail',
            ['id' => $entry['id']]
        );

        self::assertSame(200, $thumbnail->getStatusCode());
        self::assertSame('image/webp', $thumbnail->getHeaderLine('Content-Type'));
        self::assertSame('private, max-age=86400', $thumbnail->getHeaderLine('Cache-Control'));
        self::assertNotSame('', (string) $thumbnail->getBody());

        $missingThumb = $this->request(
            'GET',
            '/admin/media/trash/thumbnail',
            'trashThumbnail',
            ['id' => str_repeat('a', 32)]
        );

        self::assertSame(404, $missingThumb->getStatusCode());

        $restored = $this->post('restoreTrash', ['id' => $entry['id']]);

        self::assertSame(200, $restored->getStatusCode());
        $restoredData = $this->json($restored);

        self::assertFalse($restoredData['renamed']);
        self::assertSame($unused, $restoredData['item']['path']);
        self::assertFileExists($this->projectDir . '/public/' . $unused);
        self::assertSame(0, $this->json($this->get('trash'))['total']);

        $this->post('deleteFile', ['scope' => 'editor', 'path' => $unused]);
        $id = $this->json($this->get('trash'))['items'][0]['id'];

        $permanent = $this->post('deleteTrash', ['id' => $id]);

        self::assertSame(200, $permanent->getStatusCode());
        self::assertSame(['deleted' => true], $this->json($permanent));
        self::assertSame(0, $this->json($this->get('trash'))['total']);

        $notFound = $this->post('restoreTrash', ['id' => $id]);

        self::assertSame(422, $notFound->getStatusCode());
        self::assertSame('Файл в корзине не найден.', $this->json($notFound)['error'] ?? null);

        $pending = $this->placeImage('uploads/editor/pending.png', 640, 320);
        $this->post('deleteFile', ['scope' => 'editor', 'path' => $pending]);
        $emptied = $this->post('emptyTrash', []);

        self::assertSame(200, $emptied->getStatusCode());
        self::assertSame(['deleted' => 1], $this->json($emptied));
        self::assertSame(0, $this->json($this->get('trash'))['total']);
    }

    public function testBulkDeleteEnforcesLimitAndReportsSkippedAndFailed(): void
    {
        $limitPaths = array_map(
            static fn(int $index): string => 'uploads/editor/missing-' . $index . '.png',
            range(1, 101)
        );
        $overLimit = $this->post('bulkDelete', ['scope' => 'editor', 'paths' => $limitPaths]);

        self::assertSame(422, $overLimit->getStatusCode());
        self::assertSame(
            'За один раз можно удалить не более 100 файлов.',
            $this->json($overLimit)['error'] ?? null
        );

        $empty = $this->post('bulkDelete', ['scope' => 'editor', 'paths' => []]);
        self::assertSame(422, $empty->getStatusCode());
        self::assertSame('Выберите файлы.', $this->json($empty)['error'] ?? null);

        $notArray = $this->post('bulkDelete', ['scope' => 'editor', 'paths' => 'uploads/editor/x.png']);
        self::assertSame(422, $notArray->getStatusCode());
        self::assertSame('Не переданы файлы.', $this->json($notArray)['error'] ?? null);

        $used = $this->placeImage('uploads/editor/used.png', 640, 320);
        $unused = $this->placeImage('uploads/editor/unused.png', 640, 320);
        $this->saveArticle('bulk-delete', '<img src="/' . $used . '" alt="">');

        $report = $this->json($this->post('bulkDelete', [
            'scope' => 'editor',
            'paths' => [$used, $unused, 'uploads/editor/missing.png'],
        ]));

        self::assertSame(['deleted' => 1, 'skipped' => 1, 'failed' => 1], $report);
        self::assertFileExists($this->projectDir . '/public/' . $used);
        self::assertFileDoesNotExist($this->projectDir . '/public/' . $unused);
        self::assertSame(1, $this->json($this->get('trash'))['total']);
    }

    public function testBulkMoveEnforcesLimitRewritesReferencesAndReports(): void
    {
        $limitPaths = array_map(
            static fn(int $index): string => 'uploads/editor/source/file-' . $index . '.png',
            range(1, 51)
        );
        $overLimit = $this->post('bulkMove', [
            'scope' => 'editor',
            'target' => '',
            'paths' => $limitPaths,
        ]);

        self::assertSame(422, $overLimit->getStatusCode());
        self::assertSame(
            'За один раз можно переместить не более 50 файлов.',
            $this->json($overLimit)['error'] ?? null
        );

        $this->manager->createFolder('editor', '', 'source');
        $this->manager->createFolder('editor', '', 'target');
        $first = $this->placeImage('uploads/editor/source/a.png', 640, 320);
        $second = $this->placeImage('uploads/editor/source/b.png', 640, 320);
        $this->saveArticle('bulk-move', '<img src="/' . $first . '" alt="">');

        $invalidTarget = $this->post('bulkMove', [
            'scope' => 'editor',
            'target' => 'missing',
            'paths' => [$first],
        ]);
        self::assertSame(422, $invalidTarget->getStatusCode());

        $response = $this->post('bulkMove', [
            'scope' => 'editor',
            'target' => 'target',
            'paths' => [$first, $second],
        ]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['moved' => 2, 'skipped' => 0, 'failed' => 0], $this->json($response));
        self::assertFileExists($this->projectDir . '/public/uploads/editor/target/a.png');
        self::assertFileExists($this->projectDir . '/public/uploads/editor/target/b.png');

        $article = Article::query()->where('slug', 'bulk-move')->first();
        self::assertNotNull($article);
        self::assertStringContainsString('uploads/editor/target/a.png', (string) $article->content);

        $sameTarget = $this->post('bulkMove', [
            'scope' => 'editor',
            'target' => 'target',
            'paths' => ['uploads/editor/target/a.png'],
        ]);

        self::assertSame(['moved' => 0, 'skipped' => 1, 'failed' => 0], $this->json($sameTarget));
    }

    public function testFolderEndpointsReturnJsonAndValidateRequests(): void
    {
        $created = $this->post('createFolder', ['scope' => 'editor', 'path' => '', 'name' => 'docs']);
        self::assertSame(201, $created->getStatusCode());
        self::assertSame(
            ['name' => 'docs', 'path' => 'docs', 'empty' => true],
            $this->json($created)['folder'] ?? null
        );

        $duplicate = $this->post('createFolder', ['scope' => 'editor', 'path' => '', 'name' => 'docs']);
        self::assertSame(422, $duplicate->getStatusCode());

        $tree = $this->json($this->get('folders', ['scope' => 'editor']));
        self::assertSame('editor', $tree['scope']);
        self::assertSame([['name' => 'docs', 'path' => 'docs', 'depth' => 1]], $tree['folders']);

        $renamed = $this->post('renameFolder', ['scope' => 'editor', 'path' => 'docs', 'name' => 'guides']);
        self::assertSame(200, $renamed->getStatusCode());
        self::assertSame('guides', $this->json($renamed)['folder']['path'] ?? null);
        self::assertSame(0, $this->json($renamed)['affected_articles'] ?? null);

        $this->post('createFolder', ['scope' => 'editor', 'path' => '', 'name' => 'archive']);
        $moved = $this->post('moveFolder', ['scope' => 'editor', 'path' => 'guides', 'target' => 'archive']);

        self::assertSame(200, $moved->getStatusCode());
        self::assertSame('archive/guides', $this->json($moved)['folder']['path'] ?? null);

        $file = $this->placeImage('uploads/editor/archive/guides/photo.png', 640, 320);
        $nonEmpty = $this->post('deleteFolder', ['scope' => 'editor', 'path' => 'archive/guides']);
        self::assertSame(422, $nonEmpty->getStatusCode());
        self::assertFileExists($this->projectDir . '/public/' . $file);

        $this->post('deleteFile', ['scope' => 'editor', 'path' => $file]);
        $deleted = $this->post('deleteFolder', ['scope' => 'editor', 'path' => 'archive/guides']);

        self::assertSame(200, $deleted->getStatusCode());
        self::assertSame(['deleted' => true], $this->json($deleted));
        self::assertDirectoryDoesNotExist($this->projectDir . '/public/uploads/editor/archive/guides');
    }

    public function testRenameAndMoveFileReturnUpdatedItemAndAffectedArticles(): void
    {
        $path = $this->placeImage('uploads/editor/photo.png', 640, 320);
        $this->saveArticle('renamed-article', '<img src="/' . $path . '" alt="">');
        $this->manager->createFolder('editor', '', 'target');

        $renamed = $this->post('renameFile', [
            'scope' => 'editor',
            'path' => $path,
            'name' => 'renamed',
        ]);

        self::assertSame(200, $renamed->getStatusCode());
        $renamedData = $this->json($renamed);
        self::assertSame('uploads/editor/renamed.png', $renamedData['item']['path'] ?? null);
        self::assertSame(1, $renamedData['affected_articles'] ?? null);

        $moved = $this->post('moveFile', [
            'scope' => 'editor',
            'path' => 'uploads/editor/renamed.png',
            'target' => 'target',
        ]);

        self::assertSame(200, $moved->getStatusCode());
        $movedData = $this->json($moved);
        self::assertSame('uploads/editor/target/renamed.png', $movedData['item']['path'] ?? null);
        self::assertSame(1, $movedData['affected_articles'] ?? null);
    }

    public function testMetadataEndpointPersistsAndFollowsFileLifecycle(): void
    {
        $path = $this->placeImage('uploads/editor/photo.png', 640, 320);
        $this->saveArticle('metadata-used', '<img src="/' . $path . '" alt="">');

        $response = $this->post('updateMetadata', [
            'scope' => 'editor',
            'path' => $path,
            'alt' => '  Кот в траве  ',
            'caption' => '  Летний день  ',
        ]);

        self::assertSame(200, $response->getStatusCode());
        $item = $this->json($response)['item'] ?? [];
        self::assertSame('Кот в траве', $item['alt'] ?? null);
        self::assertSame('Летний день', $item['caption'] ?? null);
        self::assertSame(1, $item['usages'] ?? null);

        $list = $this->json($this->get('items', ['scope' => 'editor']));
        self::assertSame('Кот в траве', $list['items'][0]['alt'] ?? null);
        self::assertSame('Летний день', $list['items'][0]['caption'] ?? null);

        $renamed = $this->json($this->post('renameFile', [
            'scope' => 'editor',
            'path' => $path,
            'name' => 'renamed-photo',
        ]));

        self::assertSame('Кот в траве', $renamed['item']['alt'] ?? null);
        self::assertSame('Летний день', $renamed['item']['caption'] ?? null);

        $renamedPath = $renamed['item']['path'];
        $tooLong = $this->post('updateMetadata', [
            'scope' => 'editor',
            'path' => $renamedPath,
            'alt' => str_repeat('а', 256),
            'caption' => '',
        ]);

        self::assertSame(422, $tooLong->getStatusCode());
        self::assertSame(
            'Alt-текст не должен превышать 255 символов.',
            $this->json($tooLong)['error'] ?? null
        );

        $missing = $this->post('updateMetadata', [
            'scope' => 'editor',
            'path' => 'uploads/editor/missing.png',
            'alt' => 'Alt',
            'caption' => '',
        ]);

        self::assertSame(422, $missing->getStatusCode());
        self::assertSame('Файл не найден.', $this->json($missing)['error'] ?? null);

        $unused = $this->placeImage('uploads/editor/trash-meta.png', 640, 320);
        $this->post('updateMetadata', [
            'scope' => 'editor',
            'path' => $unused,
            'alt' => 'Для корзины',
            'caption' => 'Подпись',
        ]);
        self::assertSame(200, $this->post('deleteFile', ['scope' => 'editor', 'path' => $unused])->getStatusCode());
        $trash = $this->json($this->get('trash'));
        self::assertSame('Для корзины', $trash['items'][0]['alt'] ?? null);
        self::assertSame('Подпись', $trash['items'][0]['caption'] ?? null);

        $restored = $this->json($this->post('restoreTrash', ['id' => $trash['items'][0]['id']]));

        self::assertSame('Для корзины', $restored['item']['alt'] ?? null);
        self::assertSame('Подпись', $restored['item']['caption'] ?? null);
        self::assertSame($unused, $restored['item']['path'] ?? null);
    }

    /**
     * @param array<string, string> $query
     */
    private function get(string $method, array $query = [], bool $auth = true): ResponseInterface
    {
        return $this->request('GET', '/admin/media/' . $method, $method, $query, [], $auth);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, UploadedFile> $files
     */
    private function post(string $method, array $body = [], array $files = [], bool $withCsrf = true): ResponseInterface
    {
        $request = new ServerRequest(
            method: 'POST',
            uri: '/admin/media/' . $method,
            parsedBody: $body,
            uploadedFiles: $files,
        );

        if ($withCsrf) {
            $request = $request->withHeader('X-CSRF-Token', $this->csrf->token());
        }

        return $this->dispatch(
            static function (MediaController $controller, ServerRequestInterface $req) use ($method): ResponseInterface {
                return match ($method) {
                    'createFolder' => $controller->createFolder($req),
                    'deleteFolder' => $controller->deleteFolder($req),
                    'renameFolder' => $controller->renameFolder($req),
                    'moveFolder' => $controller->moveFolder($req),
                    'renameFile' => $controller->renameFile($req),
                    'moveFile' => $controller->moveFile($req),
                    'upload' => $controller->upload($req),
                    'updateMetadata' => $controller->updateMetadata($req),
                    'deleteFile' => $controller->deleteFile($req),
                    'bulkDelete' => $controller->bulkDelete($req),
                    'bulkMove' => $controller->bulkMove($req),
                    'restoreTrash' => $controller->restoreTrash($req),
                    'deleteTrash' => $controller->deleteTrash($req),
                    'emptyTrash' => $controller->emptyTrash(),
                    'refreshSummary' => $controller->refreshSummary(),
                    default => throw new \LogicException('Неизвестное действие: ' . $method),
                };
            },
            $request,
            true
        );
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @param array<string, UploadedFile> $files
     */
    private function request(
        string $httpMethod,
        string $uri,
        string $method,
        array $query = [],
        array $body = [],
        bool $auth = true,
        array $files = [],
    ): ResponseInterface {
        $request = new ServerRequest(
            method: $httpMethod,
            uri: $uri,
            queryParams: $query,
            parsedBody: $body,
            uploadedFiles: $files,
        );

        return $this->dispatch(
            static function (MediaController $controller, ServerRequestInterface $req) use ($method): ResponseInterface {
                return match ($method) {
                    'items' => $controller->items($req),
                    'folders' => $controller->folders($req),
                    'trash' => $controller->trash($req),
                    'trashThumbnail' => $controller->trashThumbnail($req),
                    default => throw new \LogicException('Неизвестное действие: ' . $method),
                };
            },
            $request,
            $auth
        );
    }

    private function dispatch(callable $action, ServerRequestInterface $request, bool $auth): ResponseInterface
    {
        if ($auth) {
            $_SESSION['auth_user_id'] = $this->userId;
        } else {
            unset($_SESSION['auth_user_id']);
        }

        $authService = new AuthService(
            $this->session,
            $this->users,
            new LoginThrottle($this->throttleDir)
        );
        $controller = new MediaController(
            $authService,
            new Flash($this->session),
            new FrontView(new Environment(new ArrayLoader())),
            $this->manager,
            $this->references,
            ['assets_base' => ''],
            null,
            null,
            $this->summary,
        );

        $core = new class ($action, $controller) implements RequestHandlerInterface {
            /** @var callable */
            private $action;

            public function __construct(callable $action, private MediaController $controller)
            {
                $this->action = $action;
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ($this->action)($this->controller, $request);
            }
        };

        $authMiddleware = new AuthMiddleware($authService);
        $withAuth = new class ($authMiddleware, $core) implements RequestHandlerInterface {
            public function __construct(
                private AuthMiddleware $middleware,
                private RequestHandlerInterface $next,
            ) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->middleware->process($request, $this->next);
            }
        };

        return (new CsrfMiddleware($this->csrf))->process($request, $withAuth);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(ResponseInterface $response): array
    {
        $decoded = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function placeImage(string $relative, int $width = 120, int $height = 80): string
    {
        $absolute = $this->projectDir . '/public/' . $relative;
        @mkdir(dirname($absolute), 0o775, true);
        $image = imagecreatetruecolor($width, $height);
        self::assertNotFalse($image);
        imagefill($image, 0, 0, imagecolorallocate($image, 30, 120, 200));
        imagepng($image, $absolute);
        imagedestroy($image);

        return $relative;
    }

    private function imageFile(string $name, int $width, int $height): string
    {
        $path = $this->projectDir . '/' . $name;
        @mkdir($this->projectDir, 0o775, true);
        $image = imagecreatetruecolor($width, $height);
        self::assertNotFalse($image);
        imagefill($image, 0, 0, imagecolorallocate($image, 30, 120, 200));
        imagepng($image, $path);
        imagedestroy($image);

        return $path;
    }

    private function noisyImageFile(string $name, int $width, int $height): string
    {
        $path = $this->projectDir . '/' . $name;
        @mkdir($this->projectDir, 0o775, true);
        $image = imagecreatetruecolor($width, $height);
        self::assertNotFalse($image);
        $seed = 12345;

        for ($y = 0; $y < $height; ++$y) {
            for ($x = 0; $x < $width; ++$x) {
                $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
                $red = ($seed >> 16) & 255;
                $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
                $green = ($seed >> 16) & 255;
                $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
                $blue = ($seed >> 16) & 255;
                imagesetpixel($image, $x, $y, ($red << 16) | ($green << 8) | $blue);
            }
        }

        imagepng($image, $path);
        imagedestroy($image);

        return $path;
    }

    private function saveArticle(string $slug, string $content): void
    {
        Article::query()->create([
            'author_id' => $this->userId,
            'title' => 'Статья ' . $slug,
            'slug' => $slug,
            'content' => $content,
            'status' => 'draft',
        ]);
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }

        @rmdir($directory);
    }
}
