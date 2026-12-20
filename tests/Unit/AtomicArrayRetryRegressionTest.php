<?php

namespace Webrek\MongoPermission\Tests\Unit;

use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use MongoDB\Laravel\Query\Builder as MongoBuilder;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Webrek\MongoPermission\Support\AtomicArray;

class AtomicArrayRetryRegressionTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    public function test_continuous_contention_is_bounded_and_does_not_change_the_callers_snapshot(): void
    {
        $writes = 0;
        $model = $this->modelWithCompetingWrites(function () use (&$writes): int {
            $writes++;

            return 0;
        });

        try {
            AtomicArray::mutate($model, 'permission_ids', fn (array $ids) => [...$ids, 'added']);
            $this->fail('Persistent contention must return control to the caller.');
        } catch (RuntimeException $e) {
            $this->assertSame('Concurrent grant updates exceeded the retry limit. Retry the operation.', $e->getMessage());
        }

        $this->assertSame(20, $writes);
        $this->assertSame(['stale'], $model->permission_ids);
        $this->assertSame(['stale'], $model->getRawOriginal('permission_ids'));
    }

    public function test_the_last_allowed_write_can_succeed_using_the_fresh_snapshot(): void
    {
        $writes = 0;
        $model = $this->modelWithCompetingWrites(function () use (&$writes): int {
            return ++$writes === 20 ? 1 : 0;
        });

        $result = AtomicArray::mutate($model, 'permission_ids', fn (array $ids) => [...$ids, 'added']);

        $this->assertSame(20, $writes);
        $this->assertSame([['fresh'], ['fresh', 'added']], $result);
        $this->assertSame(['fresh', 'added'], $model->permission_ids);
        $this->assertFalse($model->isDirty('permission_ids'));
    }

    private function modelWithCompetingWrites(Closure $write): Model
    {
        $model = Mockery::mock(Model::class)->makePartial();
        $model->setKeyType('string');
        $model->exists = true;
        $model->setRawAttributes(['id' => 'subject', 'permission_ids' => ['stale']], true);

        $fresh = new class extends Model {};
        $fresh->setKeyType('string');
        $fresh->exists = true;
        $fresh->setRawAttributes(['id' => 'subject', 'permission_ids' => ['fresh']], true);

        $mongo = Mockery::mock(MongoBuilder::class);
        $mongo->shouldReceive('where')->with('permission_ids', '=', ['fresh'])->andReturnSelf();

        $query = Mockery::mock(EloquentBuilder::class);
        $query->shouldReceive('findOrFail')->with('subject')->andReturn($fresh);
        $query->shouldReceive('whereKey')->with('subject')->andReturnSelf();
        $query->shouldReceive('getQuery')->andReturn($mongo);
        $query->shouldReceive('update')->with(['permission_ids' => ['fresh', 'added']])->andReturnUsing($write);
        $model->shouldReceive('newQuery')->andReturn($query);

        return $model;
    }
}
