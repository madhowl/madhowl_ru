<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Schema;
use App\Models\Page;
use App\Repositories\PageRepository;
use Illuminate\Database\Capsule\Manager as Capsule;
use PHPUnit\Framework\TestCase;

final class PageRepositoryTest extends TestCase
{
    private PageRepository $repository;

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

        $this->repository = new PageRepository();
    }

    public function testFindAllAndFooterOrdering(): void
    {
        $this->page('О компании', 'about', true, 2);
        $this->page('Политика', 'privacy', false, 0);
        $this->page('Контакты', 'contacts', true, 1);

        $all = $this->repository->findAll();
        self::assertSame(['privacy', 'contacts', 'about'], $all->pluck('slug')->all());

        $footer = $this->repository->findForFooter();
        self::assertSame(['contacts', 'about'], $footer->pluck('slug')->all());
    }

    public function testFindBySlugAndSlugUniqueness(): void
    {
        $page = $this->page('О компании', 'about', true, 0);
        $other = $this->page('Другая', 'contacts', false, 0);

        self::assertSame($page->id, $this->repository->findBySlug('about')?->id);
        self::assertNull($this->repository->findBySlug('missing'));
        self::assertTrue($this->repository->slugExists('about'));
        self::assertFalse($this->repository->slugExists('about', (int) $page->id));
        self::assertTrue($this->repository->slugExists('about', (int) $other->id));
    }

    public function testSaveAndDeletePage(): void
    {
        $page = new Page([
            'title' => 'Услуги',
            'slug' => 'services',
            'content' => '<p>Описание</p>',
            'meta_description' => 'Услуги сайта',
            'show_in_footer' => true,
            'sort_order' => 5,
        ]);

        $this->repository->save($page);

        $loaded = $this->repository->findById((int) $page->id);
        self::assertNotNull($loaded);
        self::assertTrue($loaded->show_in_footer);
        self::assertSame(5, $loaded->sort_order);
        self::assertSame('/pages/services', $loaded->url());

        $this->repository->delete($loaded);
        self::assertNull($this->repository->findById((int) $page->id));
        self::assertNotNull($this->repository->findByIdWithTrashed((int) $page->id));
        self::assertSame(1, $this->repository->findAllInTrash()->count());
        self::assertTrue($this->repository->slugExists('services'));
        self::assertFalse($this->repository->slugExists('services', (int) $page->id));

        $this->repository->restore($loaded);
        self::assertNotNull($this->repository->findById((int) $page->id));

        $this->repository->delete($loaded);
        $this->repository->forceDelete($loaded);
        self::assertNull(Page::withTrashed()->find($page->id));
    }

    private function page(string $title, string $slug, bool $footer, int $sortOrder): Page
    {
        return Page::query()->create([
            'title' => $title,
            'slug' => $slug,
            'content' => '<p>' . $title . '</p>',
            'show_in_footer' => $footer,
            'sort_order' => $sortOrder,
        ]);
    }
}
