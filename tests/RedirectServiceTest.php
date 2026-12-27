<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Schema;
use App\Models\RedirectRule;
use App\Repositories\RedirectRepository;
use App\Services\RedirectService;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RedirectServiceTest extends TestCase
{
    private RedirectService $service;

    protected function setUp(): void
    {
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

        $this->service = new RedirectService(new RedirectRepository());
    }

    public function testValidatesAndNormalizesSourcePath(): void
    {
        $result = $this->service->validate([
            'source_path' => ' /old-page/ ',
            'target_url' => ' /new-page ',
            'status_code' => '302',
            'is_active' => '1',
        ]);

        self::assertSame([], $result['errors']);
        self::assertSame('/old-page', $result['form']['source_path']);
        self::assertSame('/new-page', $result['form']['target_url']);
        self::assertSame(302, $result['form']['status_code']);
        self::assertTrue($result['form']['is_active']);
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidRules(): array
    {
        return [
            'empty path' => [['source_path' => '', 'target_url' => '/new'], 'Укажите путь редиректа.'],
            'root path' => [['source_path' => '/', 'target_url' => '/new'], 'Нельзя перенаправлять корень сайта.'],
            'relative path' => [['source_path' => 'old', 'target_url' => '/new'], 'Путь редиректа должен начинаться с /.'],
            'query in path' => [['source_path' => '/old?x=1', 'target_url' => '/new'], 'не должен содержать query-строку'],
            'fragment in path' => [['source_path' => '/old#top', 'target_url' => '/new'], 'не должен содержать query-строку'],
            'double slash' => [['source_path' => '/old//page', 'target_url' => '/new'], 'не должен содержать двойные слеши'],
            'backslash' => [['source_path' => '/old\\page', 'target_url' => '/new'], 'не должен содержать обратную косую черту'],
            'dot segment' => [['source_path' => '/old/../new', 'target_url' => '/new'], 'сегменты . или ..'],
            'encoded slash' => [['source_path' => '/old%2Fnew', 'target_url' => '/new'], 'недопустимую percent-последовательность'],
            'encoded dot' => [['source_path' => '/old/%2e%2e/new', 'target_url' => '/new'], 'недопустимую percent-последовательность'],
            'space' => [['source_path' => '/old page', 'target_url' => '/new'], 'пробелы и управляющие символы'],
            'quote' => [['source_path' => "/old'page", 'target_url' => '/new'], 'недопустимые символы'],
            'long path' => [['source_path' => '/' . str_repeat('a', 255), 'target_url' => '/new'], 'не должен превышать 255 символов'],
            'empty target' => [['source_path' => '/old', 'target_url' => ''], 'Укажите целевой URL.'],
            'javascript target' => [['source_path' => '/old', 'target_url' => 'javascript:alert(1)'], 'должен быть локальным путём или адресом http/https'],
            'ftp target' => [['source_path' => '/old', 'target_url' => 'ftp://example.com/file'], 'должен быть локальным путём или адресом http/https'],
            'protocol relative target' => [['source_path' => '/old', 'target_url' => '//evil.com/path'], 'Локальный URL не должен начинаться с //'],
            'userinfo target' => [['source_path' => '/old', 'target_url' => 'https://user:pass@example.com/path'], 'не должен содержать логин или пароль'],
            'bad local target' => [['source_path' => '/old', 'target_url' => '/new/../other'], 'Локальный URL содержит недопустимый путь'],
            'space in target' => [['source_path' => '/old', 'target_url' => 'https://example.com/a b'], 'не должен содержать пробелы'],
            'long target' => [['source_path' => '/old', 'target_url' => 'https://example.com/' . str_repeat('a', 1024)], 'не должен превышать 1024 символов'],
            'bad status' => [['source_path' => '/old', 'target_url' => '/new', 'status_code' => '307'], 'должен быть 301, 302 или 308'],
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    #[DataProvider('invalidRules')]
    public function testRejectsInvalidRules(array $input, string $expectedError): void
    {
        $result = $this->service->validate($input);

        self::assertNotSame([], $result['errors']);
        self::assertTrue(
            $this->containsError($result['errors'], $expectedError),
            'Ожидалась ошибка «' . $expectedError . '», получено: ' . implode(' | ', $result['errors'])
        );
    }

    public function testCrudAndResolveTracksHits(): void
    {
        $rule = $this->service->create([
            'source_path' => '/old-page',
            'target_url' => '/new-page',
            'status_code' => 301,
            'is_active' => true,
        ]);

        self::assertSame('/old-page', $rule->source_path);
        self::assertSame(0, $rule->hits);
        self::assertCount(1, $this->service->all());

        $found = $this->service->find((int) $rule->id);
        self::assertNotNull($found);

        $resolved = $this->service->resolve('/old-page/');
        self::assertSame(['target_url' => '/new-page', 'status_code' => 301], $resolved);
        self::assertSame(1, (int) RedirectRule::query()->find($rule->id)?->hits);
        self::assertNull($this->service->resolve('/missing'));

        $this->service->update($found, [
            'source_path' => '/old-page',
            'target_url' => 'https://example.com/new-page',
            'status_code' => 302,
            'is_active' => false,
        ]);

        $updated = $this->service->find((int) $rule->id);
        self::assertNotNull($updated);
        self::assertSame('https://example.com/new-page', $updated->target_url);
        self::assertSame(302, $updated->status_code);
        self::assertFalse($updated->is_active);
        self::assertNull($this->service->resolve('/old-page'));

        $this->service->update($updated, [
            'source_path' => '/old-page',
            'target_url' => '/new-page?from=redirect',
            'status_code' => 308,
            'is_active' => true,
        ]);

        self::assertSame(
            ['target_url' => '/new-page?from=redirect', 'status_code' => 308],
            $this->service->resolve('/old-page')
        );

        $this->service->delete($updated);
        self::assertNull($this->service->find((int) $rule->id));
    }

    public function testDuplicateSourcePathIsRejectedExceptForSameRule(): void
    {
        $rule = $this->service->create([
            'source_path' => '/duplicate',
            'target_url' => '/first',
            'status_code' => 301,
            'is_active' => true,
        ]);

        $duplicate = $this->service->validate([
            'source_path' => '/duplicate/',
            'target_url' => '/second',
            'status_code' => 301,
            'is_active' => true,
        ]);

        self::assertTrue($this->containsError($duplicate['errors'], 'Правило для этого пути уже существует.'));

        $selfUpdate = $this->service->validate([
            'source_path' => '/duplicate',
            'target_url' => '/second',
            'status_code' => 301,
            'is_active' => true,
        ], (int) $rule->id);

        self::assertSame([], $selfUpdate['errors']);
    }

    public function testRejectsSelfExternalAndChainedLoops(): void
    {
        $self = $this->service->validate([
            'source_path' => '/self',
            'target_url' => '/self/',
            'status_code' => 301,
            'is_active' => true,
        ]);
        self::assertTrue($this->containsError($self['errors'], 'Целевой адрес образует петлю редиректов.'));

        $this->service->create([
            'source_path' => '/first',
            'target_url' => '/second',
            'status_code' => 301,
            'is_active' => true,
        ]);
        $second = $this->service->create([
            'source_path' => '/second',
            'target_url' => '/third',
            'status_code' => 301,
            'is_active' => true,
        ]);

        $chain = $this->service->validate([
            'source_path' => '/third',
            'target_url' => '/first?source=chain',
            'status_code' => 301,
            'is_active' => true,
        ]);
        self::assertTrue($this->containsError($chain['errors'], 'Целевой адрес образует петлю редиректов.'));

        $update = $this->service->validate([
            'source_path' => '/second',
            'target_url' => '/first',
            'status_code' => 301,
            'is_active' => false,
        ], (int) $second->id);
        self::assertTrue($this->containsError($update['errors'], 'Целевой адрес образует петлю редиректов.'));

        $external = $this->service->validate([
            'source_path' => '/external',
            'target_url' => 'https://example.com/page',
            'status_code' => 301,
            'is_active' => true,
        ]);
        self::assertSame([], $external['errors']);

        $inactive = $this->service->create([
            'source_path' => '/inactive',
            'target_url' => '/target',
            'status_code' => 302,
            'is_active' => false,
        ]);
        self::assertFalse($inactive->is_active);

        $loopThroughInactive = $this->service->validate([
            'source_path' => '/target',
            'target_url' => '/inactive',
            'status_code' => 302,
            'is_active' => true,
        ]);
        self::assertTrue($this->containsError($loopThroughInactive['errors'], 'Целевой адрес образует петлю редиректов.'));
    }

    public function testResolveSkipsInvalidStoredRule(): void
    {
        $rule = $this->service->create([
            'source_path' => '/broken',
            'target_url' => '/target',
            'status_code' => 301,
            'is_active' => true,
        ]);

        $rule->target_url = 'javascript:alert(1)';
        $rule->save();

        self::assertNull($this->service->resolve('/broken'));
        self::assertSame(0, (int) RedirectRule::query()->find($rule->id)?->hits);

        $rule->target_url = '/target';
        $rule->status_code = 307;
        $rule->save();

        self::assertNull($this->service->resolve('/broken'));
    }

    /**
     * @param list<string> $errors
     */
    private function containsError(array $errors, string $needle): bool
    {
        foreach ($errors as $error) {
            if (str_contains($error, $needle)) {
                return true;
            }
        }

        return false;
    }
}
