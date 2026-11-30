<?php

namespace App\Http\Controllers;

use App\Models\CustomerNotification;
use App\Http\Resources\CustomerNotificationResource;
use Illuminate\Http\Request;

class CustomerNotificationController extends Controller
{
    // CUSTOMER: VIEW OWN NOTIFICATIONS
    public function index(Request $request)
    {
        return CustomerNotificationResource::collection(
            CustomerNotification::with(['customer', 'order'])
                ->where('customer_id', $request->user()->id)
                ->latest()
                ->get()
        );
    }

    // CREATE NOTIFICATION
    public function store(Request $request)
    {
        $validated = $request->validate([
            'customer_id' => 'required|exists:customer,id',
            'order_id' => 'nullable|exists:order,id',
            'order_update' => 'required|string',
            'admin_message' => 'nullable|string',
            'sent_date' => 'nullable|date',
        ]);

        $notification = CustomerNotification::create($validated);

        return (new CustomerNotificationResource($notification))
            ->response()
            ->setStatusCode(201);
    }

    // VIEW ONE NOTIFICATION
    public function show(CustomerNotification $customerNotification)
    {
        return new CustomerNotificationResource(
            $customerNotification->load(['customer', 'order'])
        );
    }

    // UPDATE NOTIFICATION
    public function update(
        Request $request,
        CustomerNotification $customerNotification
    ) {
        $validated = $request->validate([
            'order_update' => 'sometimes|string',
            'admin_message' => 'sometimes|nullable|string',
            'sent_date' => 'sometimes|nullable|date',
        ]);

        $customerNotification->update($validated);

        return new CustomerNotificationResource($customerNotification);
    }

    // DELETE NOTIFICATION
    public function destroy(CustomerNotification $customerNotification)
    {
        $customerNotification->delete();

        return response()->json([
            'message' => 'Customer notification deleted successfully'
        ]);
    }
}