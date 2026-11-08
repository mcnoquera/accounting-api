<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\BooksOfAccountsService;
use App\Services\Exports\Exporter;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** BIR books of accounts for a date range (US-20): JSON for the screen, CSV and PDF exports (audited). */
class BooksController extends Controller
{
    /** Keeps one request bounded; a year is the longest period a book is kept for. */
    private const MAX_DAYS = 366;

    public function __construct(private BooksOfAccountsService $books) {}

    public function show(Request $request, string $book): JsonResponse
    {
        $data = $this->period($request);

        return ApiResponse::ok($this->books->book($book, $data['from'], $data['to']));
    }

    public function export(Request $request, string $book, Exporter $exporter): Response
    {
        $data = $this->period($request, ['format' => ['required', Rule::in(['csv', 'pdf'])]]);
        $result = $this->books->book($book, $data['from'], $data['to']);

        return $exporter->download($result['table'], $data['format'], "book-{$book}", $data, $request->user());
    }

    /** @return array{from:string, to:string} */
    private function period(Request $request, array $extra = []): array
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            ...$extra,
        ]);
        if ((new \DateTimeImmutable($data['from']))->diff(new \DateTimeImmutable($data['to']))->days >= self::MAX_DAYS) {
            throw ValidationException::withMessages(['to' => 'Choose a period of up to one year.']);
        }

        return $data;
    }
}
