<?php

namespace App\Http\Controllers;

use App\Models\License;
use App\Models\Subscription;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class LicenseController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        // get licenses by subscription or all
        $query = License::query();

        if ($request->filled('subscription_id')) {
            $query->where('subscription_id', $request->subscription_id);
        }

        return response()->json($query->get());
    }

    /**
     * Register a device manually from the admin app.
     *
     * Dates always come from the subscription (they are not accepted from
     * the request), and the device limit is enforced like on activation.
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'subscription_id' => 'required|exists:subscriptions,id',
            'device_id' => [
                'required', 'string', 'max:255',
                Rule::unique('licenses', 'device_id')->where('subscription_id', $request->input('subscription_id')),
            ],
            'device_model' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();

        return DB::transaction(function () use ($data) {
            $subscription = Subscription::lockForUpdate()->find($data['subscription_id']);

            if (! $subscription->hasStarted()) {
                return response()->json(['errors' => [
                    'subscription_id' => ['The subscription has not been activated yet.'],
                ]], 422);
            }

            if ($subscription->licenses()->count() >= $subscription->max_devices) {
                return response()->json(['errors' => [
                    'subscription_id' => ['Device limit reached.'],
                ]], 422);
            }

            $license = $subscription->licenses()->create([
                'device_id' => $data['device_id'],
                'device_model' => $data['device_model'] ?? null,
                'start_date' => now()->startOfDay(),
                'expiry_date' => $subscription->expiry_date,
            ]);

            return response()->json([
                'message' => 'License created successfully',
                'data' => $license,
            ], 201);
        });
    }

    /**
     * Display the specified resource.
     */
    public function show($id)
    {
        $license = License::with('subscription')->find($id);

        if (! $license) {
            return response()->json(['message' => 'License not found'], 404);
        }

        return response()->json($license);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, $id)
    {
        $license = License::find($id);

        if (! $license) {
            return response()->json(['message' => 'License not found'], 404);
        }

        $validator = Validator::make($request->all(), [
            'device_model' => 'nullable|string|max:255',
            'last_sync_date' => 'nullable|date',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $license->update($validator->validated());

        return response()->json([
            'message' => 'License updated successfully',
            'data' => $license,
        ]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy($id)
    {
        $license = License::find($id);

        if (! $license) {
            return response()->json(['message' => 'License not found'], 404);
        }

        $license->delete();

        return response()->json(['message' => 'License deleted successfully']);
    }
}
