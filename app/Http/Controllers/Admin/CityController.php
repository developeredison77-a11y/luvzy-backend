<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ReorderCityRequest;
use App\Http\Requests\Admin\SaveCityRequest;
use App\Models\City;
use App\Services\Admin\AdminAuditService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class CityController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim($request->string('search')->toString());
        $cities = City::query()
            ->when($search !== '', function ($query) use ($search): void {
                $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
                $query->where(function ($nested) use ($term): void {
                    $nested->where('name', 'like', '%'.$term.'%')
                        ->orWhere('state', 'like', '%'.$term.'%')
                        ->orWhere('state_code', 'like', '%'.$term.'%');
                });
            })
            ->orderByRaw("slug = 'kochi' DESC")->orderByDesc('sort_order')->orderBy('name')
            ->paginate(20)->withQueryString();

        return Inertia::render('Admin/Cities/Index', [
            'states' => config('indian_states'),
            'cities' => $cities->through(static fn (City $city): array => [
                'id' => $city->id,
                'name' => $city->name,
                'state' => $city->state,
                'stateCode' => $city->state_code,
                'isActive' => $city->is_active,
                'isDefault' => $city->slug === 'kochi',
            ]),
            'filters' => ['search' => $search],
        ]);
    }

    public function store(SaveCityRequest $request, AdminAuditService $audit): RedirectResponse
    {
        $data = $request->validated();
        $city = DB::transaction(function () use ($request, $audit, $data): City {
            $maxOrder = (int) City::query()->lockForUpdate()->max('sort_order');
            if ($maxOrder >= 65_535) {
                throw ValidationException::withMessages(['name' => 'The city catalog has reached its supported size.']);
            }
            $city = City::query()->create([
                ...$data,
                'slug' => Str::slug($data['name'].'-'.$data['state_code']),
                'sort_order' => $maxOrder + 1,
            ]);
            $audit->record($request, 'cities.created', 'succeeded', $request->user('admin'), City::class, $city->id, 'Added registration city from admin panel.', null, $this->safeValues($city));

            return $city;
        });

        return back()->with('success', $city->name.' added to registration cities.');
    }

    public function reorder(ReorderCityRequest $request, AdminAuditService $audit): RedirectResponse
    {
        $cityId = (int) $request->validated('city_id');
        $targetId = (int) $request->validated('target_id');
        $placement = $request->validated('placement');

        DB::transaction(function () use ($request, $audit, $cityId, $targetId, $placement): void {
            $cities = City::query()
                ->orderByRaw("slug = 'kochi' DESC")
                ->orderByDesc('sort_order')
                ->orderBy('name')
                ->lockForUpdate()
                ->get(['id', 'slug', 'sort_order']);

            $orderedIds = $cities->map(static fn (City $city): int => (int) $city->id)->all();
            $cityIndex = array_search($cityId, $orderedIds, true);
            $targetIndex = array_search($targetId, $orderedIds, true);
            if ($cityIndex === false || $targetIndex === false || $cities->count() > 65_536) {
                throw ValidationException::withMessages(['city_id' => 'The city order is no longer current. Refresh and try again.']);
            }
            if ($cities->firstWhere('id', $cityId)?->slug === 'kochi') {
                throw ValidationException::withMessages(['city_id' => 'Kochi must remain the first registration city.']);
            }

            $previousOrder = $cityIndex;
            array_splice($orderedIds, $cityIndex, 1);
            $targetIndex = array_search($targetId, $orderedIds, true);
            array_splice($orderedIds, $targetIndex + ($placement === 'after' ? 1 : 0), 0, [$cityId]);
            if (($orderedIds[0] ?? null) !== (int) $cities->firstWhere('slug', 'kochi')?->id) {
                throw ValidationException::withMessages(['target_id' => 'Kochi must remain the first registration city.']);
            }

            $newOrder = array_search($cityId, $orderedIds, true);
            $case = 'CASE id '.collect($orderedIds)
                ->values()
                ->map(static fn (int $id, int $order): string => 'WHEN '.$id.' THEN '.(count($orderedIds) - $order - 1))
                ->implode(' ').' END';
            DB::table('cities')->whereIn('id', $orderedIds)->update([
                'sort_order' => DB::raw($case),
                'updated_at' => now(),
            ]);

            $audit->record(
                $request,
                'cities.reordered',
                'succeeded',
                $request->user('admin'),
                City::class,
                $cityId,
                'Reordered registration city positions.',
                ['position' => $previousOrder],
                ['position' => $newOrder, 'target_city_id' => $targetId, 'placement' => $placement],
            );
        });

        return back()->with('success', 'Registration city order updated.');
    }

    public function update(SaveCityRequest $request, City $city, AdminAuditService $audit): RedirectResponse
    {
        $data = $request->validated();
        if ($city->slug === 'kochi' && ($data['name'] !== 'Kochi' || $data['state'] !== 'Kerala' || $data['state_code'] !== 'KL')) {
            throw ValidationException::withMessages(['name' => 'The default city must remain Kochi, Kerala.']);
        }
        if ($city->slug === 'kochi' && ! $data['is_active']) {
            throw ValidationException::withMessages(['is_active' => 'Kochi is the default registration city and must remain active.']);
        }

        DB::transaction(function () use ($request, $audit, $city, $data): void {
            $locked = City::query()->lockForUpdate()->findOrFail($city->getKey());
            $before = $this->safeValues($locked);
            $locked->fill($data)->save();
            $audit->record($request, 'cities.updated', 'succeeded', $request->user('admin'), City::class, $locked->id, 'Updated registration city from admin panel.', $before, $this->safeValues($locked));
        });

        return back()->with('success', 'City settings saved.');
    }

    public function destroy(Request $request, City $city, AdminAuditService $audit): RedirectResponse
    {
        if ($city->slug === 'kochi') {
            throw ValidationException::withMessages(['city' => 'Kochi is the default registration city and cannot be deleted.']);
        }

        DB::transaction(function () use ($request, $audit, $city): void {
            $locked = City::query()->lockForUpdate()->findOrFail($city->getKey());
            $before = $this->safeValues($locked);
            $locked->delete();
            $audit->record($request, 'cities.deleted', 'succeeded', $request->user('admin'), City::class, $locked->id, 'Soft-deleted registration city from admin panel.', $before, null);
        });

        return back()->with('success', $city->name.' removed from registration options. Existing profiles are unchanged.');
    }

    private function safeValues(City $city): array
    {
        return $city->only(['name', 'state', 'state_code', 'is_active']);
    }
}
