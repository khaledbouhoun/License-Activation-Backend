<?php

namespace App\Http\Controllers;

use App\Models\Subscription;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class SubscriptionController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $subscriptions = Subscription::with(['client', 'application'])
            ->withCount('licenses')
            ->get();

        return response()->json($subscriptions);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'client_id' => 'required|exists:clients,id',
            'application_id' => 'required|exists:applications,id',
            'type_app' => 'sometimes|integer|min:0|max:255',
            'license_key' => 'sometimes|nullable|string|min:8|max:64|unique:subscriptions,license_key',
            'max_devices' => 'required|integer|min:1',
            'duration' => 'required|integer|min:1',
            'start_date' => 'nullable|date',
            'expiry_date' => 'nullable|date|after:start_date',
            'note' => 'nullable|string',
            'is_active' => 'boolean',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        // Only validated fields are stored (no mass assignment of anything else).
        $data = $validator->validated();

        if (empty($data['license_key'])) {
            $data['license_key'] = $this->generateLicenseKey();
        }

        // A start date given without an expiry gets one from the duration.
        if (! empty($data['start_date']) && empty($data['expiry_date'])) {
            $data['expiry_date'] = Subscription::expiryFrom($data['start_date'], (int) $data['duration']);
        }

        $subscription = Subscription::create($data);

        return response()->json([
            'message' => 'Subscription created successfully',
            'data' => $subscription->fresh(),
        ], 201);
    }

    /**
     * Display the specified resource.
     */
    public function show($id)
    {
        $subscription = Subscription::with(['client', 'application', 'licenses'])->find($id);

        if (! $subscription) {
            return response()->json(['message' => 'Subscription not found'], 404);
        }

        return response()->json($subscription);
    }

    /**
     * Update the specified resource in storage.
     *
     * Changing the duration of a started subscription renews it: the expiry
     * is recomputed from the start date and every device follows it.
     */
    public function update(Request $request, $id)
    {
        $subscription = Subscription::find($id);

        if (! $subscription) {
            return response()->json(['message' => 'Subscription not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'client_id' => 'sometimes|required|exists:clients,id',
            'application_id' => 'sometimes|required|exists:applications,id',
            'type_app' => 'sometimes|integer|min:0|max:255',
            'max_devices' => 'sometimes|required|integer|min:1',
            'duration' => 'sometimes|required|integer|min:1',
            'start_date' => 'sometimes|nullable|date',
            'expiry_date' => 'sometimes|nullable|date',
            'note' => 'nullable|string',
            'is_active' => 'boolean',
        ]);

        // Compare the expiry with the start date being sent, or the stored one.
        $validator->after(function ($validator) use ($request, $subscription) {
            if (! $request->filled('expiry_date') || $validator->errors()->isNotEmpty()) {
                return;
            }

            $start = $request->exists('start_date') ? $request->input('start_date') : $subscription->start_date;

            if ($start && Carbon::parse($request->input('expiry_date'))->lte(Carbon::parse($start))) {
                $validator->errors()->add('expiry_date', 'The expiry date must be a date after the start date.');
            }
        });

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $subscription->update($validator->validated());

        return response()->json([
            'message' => 'Subscription updated successfully',
            'data' => $subscription,
        ]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
        $subscription = Subscription::find($id);

        if (! $subscription) {
            return response()->json(['message' => 'Subscription not found'], 404);
        }

        $subscription->delete();

        return response()->json(['message' => 'Subscription deleted successfully']);
    }

    private function generateLicenseKey(): string
    {
        do {
            $key = implode('-', array_map(fn () => Str::upper(Str::random(4)), range(1, 4)));
        } while (Subscription::where('license_key', $key)->exists());

        return $key;
    }
}
