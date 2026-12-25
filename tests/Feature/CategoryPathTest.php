<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\User;
use App\Services\LicenseService;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CategoryPathTest extends TestCase
{
    use RefreshDatabase;

    private Category $food;
    private Category $drinks;
    private Category $juices;
    private Category $natural;
    private Category $mango;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PermissionSeeder::class);
        $this->mock(LicenseService::class, function ($mock) {
            $mock->shouldReceive('getStatus')->andReturn([
                'is_read_only' => false,
                'status'       => 'active',
                'message'      => 'active',
            ]);
            $mock->shouldReceive('ensureActiveLicense')->andReturnNull();
        });

        $this->food = Category::create(['name' => 'مواد غذائية']);
        $this->drinks = Category::create(['name' => 'مشروبات']);
        $this->juices = Category::create(['name' => 'عصائر', 'parent_id' => $this->food->id]);
        $this->natural = Category::create(['name' => 'عصائر طبيعية', 'parent_id' => $this->juices->id]);
        $this->mango = Category::create(['name' => 'مانجو', 'parent_id' => $this->natural->id]);

        $user = User::factory()->create();
        $user->assignRole('Super Admin');
        Sanctum::actingAs($user);
    }

    public function test_moving_category_updates_paths_of_all_descendants(): void
    {
        $this->mango->delete();

        $this->moveJuicesTo($this->drinks->id)->assertOk();
        $this->assertJuicesTreeUnder("{$this->drinks->id}/");

        // النقل إلى المستوى الأول
        $this->moveJuicesTo(null)->assertOk();
        $this->assertJuicesTreeUnder('');

        $this->assertSame("{$this->food->id}/", $this->food->fresh()->path);
    }

    public function test_category_cannot_be_moved_under_itself_or_its_descendants(): void
    {
        foreach ([$this->juices, $this->natural, $this->mango] as $parent) {
            $this->moveJuicesTo($parent->id)->assertUnprocessable()->assertJsonValidationErrors(['parent_id']);
        }

        $this->assertJuicesTreeUnder("{$this->food->id}/");
    }

    public function test_migration_repairs_stale_paths_only(): void
    {
        DB::table('categories')->where('id', $this->natural->id)->update(['path' => "{$this->drinks->id}/99/"]);
        DB::table('categories')->where('id', $this->mango->id)->update(['path' => null]);

        $migration = require database_path('migrations/2026_12_25_184439_rebuild_category_paths.php');
        $migration->up();
        $migration->up();

        $this->assertJuicesTreeUnder("{$this->food->id}/");
        $this->assertSame("{$this->drinks->id}/", $this->drinks->fresh()->path);
    }

    private function moveJuicesTo(?int $parentId)
    {
        return $this->putJson("/api/categories/{$this->juices->id}", ['name' => 'عصائر', 'parent_id' => $parentId]);
    }

    private function assertJuicesTreeUnder(string $prefix): void
    {
        $juicesPath = $prefix . $this->juices->id . '/';
        $naturalPath = $juicesPath . $this->natural->id . '/';

        $this->assertSame($juicesPath, $this->pathOf($this->juices));
        $this->assertSame($naturalPath, $this->pathOf($this->natural));
        $this->assertSame($naturalPath . $this->mango->id . '/', $this->pathOf($this->mango));
    }

    private function pathOf(Category $category): ?string
    {
        return Category::withTrashed()->find($category->id)->path;
    }
}
