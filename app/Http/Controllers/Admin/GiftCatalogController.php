<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\DeleteGiftRequest;
use App\Http\Requests\Admin\ReorderGiftRequest;
use App\Http\Requests\Admin\SaveGiftRequest;
use App\Models\Gift;
use App\Services\Admin\AdminAuditService;
use App\Support\GiftImage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Admin "Gift management": the shared in-call gift catalog. Edits only change future gifts: call gifts and requests
 * freeze the gift's name, image and coins when they are written. Writes lock the gift row only (the call gift service
 * takes a shared lock on it, so an edit waits for a running send and a send waits for the edit).
 */
final class GiftCatalogController extends Controller
{
    public function index(Request $request): Response
    {
        $gifts = Gift::query()->withCount(['callGifts', 'callGiftRequests'])->orderBy('display_order')->orderBy('id')->get();
        $nextDisplayOrder = $gifts->isEmpty() ? 0 : min(65_535, (int) $gifts->max('display_order') + 1);

        return Inertia::render('Admin/GiftCatalog/Index', [
            'gifts' => $gifts->map(static fn (Gift $gift): array => [
                'id' => $gift->id,
                'code' => $gift->code,
                'name' => $gift->name,
                'coinPrice' => $gift->coin_price,
                'isActive' => $gift->is_active,
                'displayOrder' => $gift->display_order,
                'imageUrl' => GiftImage::url($gift->image_path),
                'timesUsed' => (int) $gift->call_gifts_count,
                'inHistory' => $gift->call_gifts_count > 0 || $gift->call_gift_requests_count > 0,
            ])->values(),
            'nextDisplayOrder' => $nextDisplayOrder,
            'can' => ['manage' => $request->user('admin')?->hasPermission('gifts.settings.manage') ?? false],
        ]);
    }

    public function store(SaveGiftRequest $request, AdminAuditService $audit): RedirectResponse
    {
        $data = $request->safe()->except(['reason', 'image', 'remove_image']);
        $encoded = $request->file('image') === null ? null : GiftImage::encode($request->file('image'));
        $stored = null;
        try {
            DB::transaction(function () use ($request, $audit, $data, $encoded, &$stored): void {
                $data['display_order'] ??= Gift::query()->exists() ? min(65_535, ((int) Gift::query()->max('display_order')) + 1) : 0;
                $gift = Gift::query()->create($data);
                if ($encoded !== null) {
                    $stored = GiftImage::put($gift->id, $encoded);
                    $gift->forceFill(['image_path' => $stored])->save();
                }
                $audit->record($request, 'gifts.catalog.created', 'succeeded', $request->user('admin'), Gift::class, $gift->id, $request->string('reason')->trim()->toString(), null, $this->safeValues($gift));
            });
        } catch (Throwable $e) {
            // The transaction rolled back: the file just written has no row, so it must not stay behind.
            GiftImage::delete($stored);
            throw $e;
        }

        return back()->with('success', 'Gift created. It shows in the call gift list right away.');
    }

    public function update(SaveGiftRequest $request, Gift $gift, AdminAuditService $audit): RedirectResponse
    {
        $data = $request->safe()->except(['reason', 'image', 'remove_image', 'display_order']);
        $displayOrder = $request->safe()->input('display_order');
        $encoded = $request->file('image') === null ? null : GiftImage::encode($request->file('image'));
        $removeImage = $encoded === null && $request->boolean('remove_image');
        $stored = null;
        try {
            DB::transaction(function () use ($request, $audit, $gift, $data, $displayOrder, $encoded, $removeImage, &$stored): void {
                $locked = Gift::query()->lockForUpdate()->findOrFail($gift->getKey());
                $before = $this->safeValues($locked);
                $oldPath = $locked->image_path;
                $locked->fill($data);
                if ($displayOrder !== null) {
                    $locked->display_order = (int) $displayOrder;
                }
                if ($encoded !== null) {
                    $stored = GiftImage::put($locked->id, $encoded);
                    $locked->image_path = $stored;
                } elseif ($removeImage) {
                    $locked->image_path = null;
                }
                $locked->save();
                // The old file goes only once the new state is committed, and only when no call gift or request
                // snapshot still shows it; a rollback keeps it (and drops the new one below).
                if ($oldPath !== null && $oldPath !== $locked->image_path) {
                    GiftImage::deleteIfUnreferenced($oldPath);
                }
                $audit->record($request, 'gifts.catalog.updated', 'succeeded', $request->user('admin'), Gift::class, $locked->id, $request->string('reason')->trim()->toString(), $before, $this->safeValues($locked));
            });
        } catch (Throwable $e) {
            GiftImage::delete($stored);
            throw $e;
        }

        return back()->with('success', 'Gift updated for future gifts. Gifts already sent keep their price and name.');
    }

    public function reorder(ReorderGiftRequest $request, AdminAuditService $audit): RedirectResponse
    {
        $giftId = (int) $request->validated('gift_id');
        $targetId = (int) $request->validated('target_id');
        $placement = $request->validated('placement');

        DB::transaction(function () use ($request, $audit, $giftId, $targetId, $placement): void {
            $gifts = Gift::query()->orderBy('display_order')->orderBy('id')->lockForUpdate()->get(['id', 'display_order']);

            if ($gifts->count() > 65_536) {
                throw ValidationException::withMessages(['gift_id' => 'The gift catalog exceeds the supported listing-position range.']);
            }

            $orderedIds = $gifts->map(static fn (Gift $gift): int => (int) $gift->id)->all();
            $originalIndex = array_search($giftId, $orderedIds, true);
            $targetIndex = array_search($targetId, $orderedIds, true);
            if ($originalIndex === false || $targetIndex === false) {
                throw ValidationException::withMessages(['gift_id' => 'The selected gift order is no longer current. Refresh and try again.']);
            }

            $previousOrder = (int) $gifts->firstWhere('id', $giftId)->display_order;
            array_splice($orderedIds, $originalIndex, 1);
            $targetIndex = array_search($targetId, $orderedIds, true);
            array_splice($orderedIds, $targetIndex + ($placement === 'after' ? 1 : 0), 0, [$giftId]);

            $newOrder = array_search($giftId, $orderedIds, true);
            $case = 'CASE id '.collect($orderedIds)
                ->values()
                ->map(static fn (int $id, int $order): string => 'WHEN '.$id.' THEN '.$order)
                ->implode(' ').' END';
            DB::table('gifts')->whereIn('id', $orderedIds)->update([
                'display_order' => DB::raw($case),
                'updated_at' => now(),
            ]);

            $audit->record(
                $request,
                'gifts.catalog.reordered',
                'succeeded',
                $request->user('admin'),
                Gift::class,
                $giftId,
                'Reordered gift listing positions in the catalog.',
                ['display_order' => $previousOrder],
                ['display_order' => $newOrder, 'target_gift_id' => $targetId, 'placement' => $placement],
            );
        });

        return back()->with('success', 'Gift listing position updated.');
    }

    /** A gift in call history is deactivated and kept (history points at it); an unused one is deleted. */
    public function destroy(DeleteGiftRequest $request, Gift $gift, AdminAuditService $audit): RedirectResponse
    {
        $deactivated = false;
        DB::transaction(function () use ($request, $audit, $gift, &$deactivated): void {
            $locked = Gift::query()->lockForUpdate()->findOrFail($gift->getKey());
            $before = $this->safeValues($locked);
            $reason = $request->string('reason')->trim()->toString();
            $used = $locked->callGifts()->exists() || $locked->callGiftRequests()->exists();

            if ($used) {
                $deactivated = true;
                $locked->forceFill(['is_active' => false])->save();
                $audit->record($request, 'gifts.catalog.deactivated', 'succeeded', $request->user('admin'), Gift::class, $locked->id, $reason, $before, $this->safeValues($locked));

                return;
            }

            $locked->delete();
            GiftImage::deleteIfUnreferenced($locked->image_path);
            $audit->record($request, 'gifts.catalog.deleted', 'succeeded', $request->user('admin'), Gift::class, $locked->id, $reason, $before, null);
        });

        return back()->with('success', $deactivated ? 'This gift is in call history, so it was deactivated and kept.' : 'Gift removed.');
    }

    /** @return array<string, mixed> */
    private function safeValues(Gift $gift): array
    {
        return $gift->only(['code', 'name', 'coin_price', 'is_active', 'display_order', 'image_path']);
    }
}
