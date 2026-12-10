<?php

declare(strict_types=1);

namespace App\Http\Controllers\API\V1\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Client\PartyRequest;
use App\Services\Client\PartyService;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * @author  Rajeev Gupta
 *
 * @purpose Client portal → Customers and Vendors pages; each route carries its role (customers / vendors) as a default (routes/client.php).
 */
final class PartyController extends Controller
{
    public function __construct(private readonly PartyService $partyService) {}

    public function index(PartyRequest $request, int $business): JsonResponse
    {
        try {
            $page = $this->partyService->listParties($this->role($request), $business, $request->validated(), $this->canSeeMoney($request, $business));

            return $this->respondSuccess($page['rows'], 'Parties', meta: ['has_more' => $page['has_more']]);
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the list.');
        }
    }

    public function show(PartyRequest $request, int $business, int $party): JsonResponse
    {
        try {
            return $this->respondSuccess($this->partyService->showParty($this->role($request), $business, $party, $this->canSeeMoney($request, $business)), 'Party');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not load the details.');
        }
    }

    public function store(PartyRequest $request, int $business): JsonResponse
    {
        try {
            $party = $this->partyService->createParty($this->role($request), $business, $request->validated(), $this->canSeeMoney($request, $business));

            return $this->respondCreated($party, 'Saved.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not save.');
        }
    }

    public function update(PartyRequest $request, int $business, int $party): JsonResponse
    {
        try {
            $saved = $this->partyService->updateParty($this->role($request), $business, $party, $request->validated(), $this->canSeeMoney($request, $business));

            return $this->respondSuccess($saved, 'Saved.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not save.');
        }
    }

    public function destroy(PartyRequest $request, int $business, int $party): JsonResponse
    {
        try {
            $this->partyService->deleteParty($this->role($request), $business, $party);

            return $this->respondSuccess(null, 'Deleted.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not delete.');
        }
    }

    public function storeAddress(PartyRequest $request, int $business, int $party): JsonResponse
    {
        try {
            $saved = $this->partyService->addAddress($this->role($request), $business, $party, $request->validated(), $this->canSeeMoney($request, $business));

            return $this->respondCreated($saved, 'Address added.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not add the address.');
        }
    }

    public function updateAddress(PartyRequest $request, int $business, int $party, int $address): JsonResponse
    {
        try {
            $saved = $this->partyService->updateAddress($this->role($request), $business, $party, $address, $request->validated(), $this->canSeeMoney($request, $business));

            return $this->respondSuccess($saved, 'Address saved.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not save the address.');
        }
    }

    public function destroyAddress(PartyRequest $request, int $business, int $party, int $address): JsonResponse
    {
        try {
            $saved = $this->partyService->deleteAddress($this->role($request), $business, $party, $address, $this->canSeeMoney($request, $business));

            return $this->respondSuccess($saved, 'Address deleted.');
        } catch (Throwable $exception) {
            return $this->respondException($exception, 'Could not delete the address.');
        }
    }

    /** customers or vendors, fixed by the route, never by the request. */
    private function role(PartyRequest $request): string
    {
        return $request->route('role');
    }
}
