<?php

namespace App\Http\Controllers;

use App\PartnerReports\InvalidReportFile;
use App\PartnerReports\NorthbankImporter;
use App\PartnerReports\ReportStateChanged;
use App\PartnerReports\StaleReportFile;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class NorthbankReportController extends Controller
{
    private const FILE_RULES = ['file' => ['required', 'file', 'max:5120']];

    public function __construct(private readonly NorthbankImporter $importer) {}

    public function preview(Request $request): JsonResponse
    {
        return $this->respond($request, self::FILE_RULES, fn () => response()->json([
            'data' => $this->importer->preview($request->file('file')->getPathname())->toArray(),
        ]));
    }

    public function import(Request $request): JsonResponse
    {
        $rules = self::FILE_RULES + [
            // Multipart fields are strings, so "true" and "false" are accepted too.
            'force' => ['sometimes', 'in:0,1,true,false'],
            'expected_state' => ['nullable', 'string'],
        ];

        return $this->respond($request, $rules, function () use ($request) {
            $file = $request->file('file');
            $result = $this->importer->import(
                $file->getPathname(),
                $file->getClientOriginalName(),
                $request->boolean('force'),
                $request->input('expected_state'),
            );

            return response()->json(['data' => $result->toArray()], $result->unchanged ? 200 : 201);
        });
    }

    /** Validates the request and maps the importer's refusals to the statuses of contracts/api.md. */
    private function respond(Request $request, array $rules, Closure $action): JsonResponse
    {
        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return $this->invalid($validator->errors()->first(), array_map(
                fn (string $message) => ['line' => null, 'message' => $message],
                $validator->errors()->all(),
            ));
        }

        try {
            return $action();
        } catch (InvalidReportFile $e) {
            return $this->invalid($e->getMessage(), $e->errors);
        } catch (StaleReportFile $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'superseded'], 409);
        } catch (ReportStateChanged $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'state_changed'], 409);
        }
    }

    private function invalid(string $message, array $errors): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => $errors], 422);
    }
}
