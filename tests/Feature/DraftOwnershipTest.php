<?php

declare(strict_types=1);

use Grazulex\LaravelDraftable\Models\Draft;
use Grazulex\LaravelDraftable\Services\DraftManager;
use Illuminate\Support\Facades\Gate;
use Tests\Support\TestPost;
use Tests\Support\TestPostPolicy;
use Tests\Support\TestUser;

describe('Draft ownership', function (): void {
    beforeEach(function (): void {
        $this->mine = TestPost::create(['title' => 'Mine', 'content' => 'mine']);
        $this->other = TestPost::create(['title' => 'Other', 'content' => 'other']);

        $this->other->content = 'Unreleased content';
        $this->otherDraft = $this->other->saveDraft();
    });

    it('refuses to publish a draft of another record', function (): void {
        expect(fn () => $this->mine->publishDraft($this->otherDraft))
            ->toThrow(InvalidArgumentException::class, 'The draft does not belong to the given model');

        expect($this->mine->fresh()->content)->toBe('mine')
            ->and($this->otherDraft->fresh()->isPublished())->toBeFalse();
    });

    it('refuses to publish some fields of a draft of another record', function (): void {
        expect(fn () => $this->mine->publishDraft($this->otherDraft, ['content']))
            ->toThrow(InvalidArgumentException::class, 'The draft does not belong to the given model');

        expect($this->mine->fresh()->content)->toBe('mine');
    });

    it('refuses to preview a draft of another record', function (): void {
        expect(fn () => app(DraftManager::class)->previewDraft($this->mine, $this->otherDraft))
            ->toThrow(InvalidArgumentException::class, 'The draft does not belong to the given model');
    });

    it('checks ownership before asking the policy', function (): void {
        config(['laravel-draftable.authorization.enabled' => true]);
        Gate::policy(TestPost::class, TestPostPolicy::class);
        $this->actingAs(TestUser::create(['name' => 'editor', 'email' => 'editor@example.com']));

        expect(fn () => $this->mine->publishDraft($this->otherDraft))
            ->toThrow(InvalidArgumentException::class);

        expect($this->mine->fresh()->title)->toBe('Mine');
    });

    it('still publishes and previews the record own drafts', function (): void {
        $this->mine->content = 'Mine, edited';
        $draft = $this->mine->saveDraft();

        expect(app(DraftManager::class)->previewDraft($this->mine, $draft)->content)->toBe('Mine, edited')
            ->and($this->mine->publishDraft($draft))->toBeTrue()
            ->and($this->mine->fresh()->content)->toBe('Mine, edited');

        // a freshly loaded instance of the same record is accepted too
        $this->mine->content = 'Again';
        $again = $this->mine->saveDraft();

        expect(TestPost::find($this->mine->id)->publishDraft(Draft::find($again->id)))->toBeTrue();
    });
});
