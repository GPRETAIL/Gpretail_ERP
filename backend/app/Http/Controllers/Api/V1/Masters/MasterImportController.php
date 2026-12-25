<?php

namespace App\Http\Controllers\Api\V1\Masters;

use App\Http\Controllers\Api\V1\Hr\EmployeeController;
use App\Http\Controllers\Controller;
use App\Support\ImportRow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\InputBag;

/** Imports use the same validation, mapping and ownership rules as individual saves. */
class MasterImportController extends Controller
{
    private const CONTROLLERS = [
        'brands' => BrandController::class, 'items' => ItemController::class,
        'products' => ProductController::class, 'suppliers' => SupplierController::class,
        'transports' => TransportController::class, 'agents' => AgentController::class,
        'taxes' => TaxController::class, 'employees' => EmployeeController::class,
        'sizes' => SizeController::class, 'size-groups' => SizeController::class,
    ];

    public function store(Request $request, string $resource, ?string $type = null)
    {
        $rows = $request->input('rows') ?? $request->all();
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) < 1 || count($rows) > 500) {
            throw ValidationException::withMessages(['rows' => 'Upload between 1 and 500 records per file.']);
        }
        $controller = match ($resource) {
            'attributes' => app(ProductAttributeController::class),
            'configurations' => app(ConfigurationController::class),
            default => app(self::CONTROLLERS[$resource] ?? abort(404)),
        };
        $method = match ($resource) {
            'attributes' => 'storeByType', 'configurations' => 'storeType',
            'size-groups' => 'groupsStore', default => 'store',
        };

        $created = DB::transaction(function () use ($rows, $request, $resource, $type, $controller, $method) {
            $count = 0;
            $reader = new ImportRow($resource);
            foreach ($rows as $index => $row) {
                try {
                    if (! is_array($row) || array_is_list($row)) {
                        throw ValidationException::withMessages(['row' => 'Expected a record with named columns.']);
                    }
                    $name = $row['name'] ?? $row['selling_name'] ?? $row['size_name'] ?? $row['group_name'] ?? $row['value'] ?? null;
                    if (! is_scalar($name) || trim((string) $name) === '') {
                        throw ValidationException::withMessages(['name' => 'Name is required.']);
                    }
                    $row = $reader->read($row); // Names, dates and amounts as typed become what the form sends.
                    $rowRequest = $request->duplicate([], $row);
                    $rowRequest->setJson(new InputBag($row));
                    $arguments = $type === null ? [$rowRequest] : [$rowRequest, $type];
                    $response = call_user_func_array([$controller, $method], $arguments);
                    if ($response->getStatusCode() >= 400) {
                        $body = $response->getData(true);
                        throw ValidationException::withMessages($body['errors'] ?? ['row' => $body['message'] ?? 'Record could not be imported.']);
                    }
                    $count++;
                } catch (ValidationException $e) {
                    throw ImportRow::refused($index, $e);
                }
            }

            return $count;
        });

        return response()->json(['success' => true, 'created' => $created, 'message' => "$created records imported."], 201);
    }
}
