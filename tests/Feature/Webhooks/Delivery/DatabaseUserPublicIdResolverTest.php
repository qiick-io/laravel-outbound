<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Qiick\Outbound\Contracts\UserPublicIdResolverContract;

/**
 * The default resolver keeps the schema check for the life of its singleton,
 * so a busy redelivery command does not inspect the users table each time.
 */
it('checks the users table for a public id only once in a process', function (): void {
    Schema::dropIfExists('redelivery_operators');
    Schema::create('redelivery_operators', function (Blueprint $operatorsTable): void {
        $operatorsTable->id();
        $operatorsTable->string('name');
    });
    $operatorId = DB::table('redelivery_operators')->insertGetId(['name' => 'Operator']);
    config()->set('outbound.webhooks.users_table', 'redelivery_operators');

    try {
        $resolver = app(UserPublicIdResolverContract::class);
        expect($resolver->publicId($operatorId))->toBeNull();

        Schema::table('redelivery_operators', function (Blueprint $operatorsTable): void {
            $operatorsTable->uuid('public_id')->nullable();
        });
        $publicId = (string) Str::uuid7();
        DB::table('redelivery_operators')->where('id', $operatorId)->update(['public_id' => $publicId]);

        // The first answer is cached: the column added mid-process is invisible.
        expect($resolver->publicId($operatorId))->toBeNull();

        $this->app->forgetInstance(UserPublicIdResolverContract::class);

        expect(app(UserPublicIdResolverContract::class)->publicId($operatorId))->toBe($publicId);
    } finally {
        config()->set('outbound.webhooks.users_table', 'users');
        Schema::dropIfExists('redelivery_operators');
    }
})->group('database-resolver');
