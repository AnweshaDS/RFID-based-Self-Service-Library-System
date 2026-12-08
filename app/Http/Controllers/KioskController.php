<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Services\ActivityLogService;
use App\Services\KohaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Session;
use App\Models\RfidCard;
use Illuminate\Support\Facades\Cache;
use App\Models\BookTag;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;

class KioskController extends Controller
{
    protected KohaService $kohaService;
    protected ActivityLogService $activityLogService;

    public function __construct(KohaService $kohaService, ActivityLogService $activityLogService)
    {
        $this->kohaService = $kohaService;
        $this->activityLogService = $activityLogService;
    }

    public function welcome()
    {
        return view('kiosk.welcome');
    }
    public function scan(Request $request)
    {
    $expected = (string) config('services.kiosk.token');
    abort_unless(
        $expected !== '' && hash_equals($expected, (string) $request->header('X-Kiosk-Token')),
        401
    );

    $uid = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', (string) $request->input('uid')));

    if ($uid === '') {
        return response()->json(['ok' => false, 'message' => 'Invalid UID'], 422);
    }

    $card = RfidCard::where('uid', $uid)->where('active', true)->first();
    if ($card) {
        Cache::put('kiosk.pending_scan', [
            'id' => uniqid(),
            'type' => 'patron',
            'cardnumber' => $card->cardnumber,
        ], 5);
        Cache::put('kiosk.rfid_scan.' . $card->cardnumber, true, 30); 
        return response()->json(['ok' => true, 'type' => 'patron']);
    }

    $book = BookTag::where('uid', $uid)->where('active', true)->first();
    if ($book) {
        Cache::put('kiosk.pending_scan', [
            'id' => uniqid(),
            'type' => 'book',
            'barcode' => $book->barcode,
        ], 15);

        return response()->json(['ok' => true, 'type' => 'book']);
    }

    Cache::put('kiosk.pending_scan', [
        'id' => uniqid(),
        'type' => 'error',
        'error' => 'Tag not registered or inactive.',
    ], 15);

    return response()->json(['ok' => false, 'message' => 'Tag not registered'], 404);
    }

    public function pollScan(Request $request)
    {
    $wanted = $request->query('type');   // 'patron', 'book', or 'none' (already logged in)

    $scan = Cache::get('kiosk.pending_scan');
    if (! $scan) {
        return response()->json(['idle' => true]);
    }

    Cache::forget('kiosk.pending_scan');   // each scan is used once

    if (($scan['type'] ?? '') === 'error') {
        return response()->json($scan);
    }

    
    // A patron card tapped while someone is logged in: tell the page to switch to that patron
    if (($scan['type'] ?? '') === 'patron' && in_array($wanted, ['book', 'none'], true)) {
        return response()->json([
            'id' => $scan['id'],
            'switch' => true,
            'cardnumber' => $scan['cardnumber'],
        ]);
    }
if ($wanted === 'none') {
        return response()->json([
            'id' => $scan['id'],
            'error' => ($scan['type'] ?? '') === 'patron'
                ? 'You are already logged in. Please log out first to use a different card.'
                : 'Open Borrow or Return first, then tap the book.',
        ]);
    }

    if (($scan['type'] ?? '') !== $wanted) {
        return response()->json([
            'id' => $scan['id'],
            'error' => $wanted === 'book'
                ? 'Please scan a book, not a card.'
                : 'Please scan your card, not a book.',
        ]);
    }

    return response()->json($scan);
}
public function showReceiptView()
{
    $receipt = Session::get('kiosk_last_receipt');

    if (! $receipt) {
        return redirect()->route('kiosk.dashboard');
    }

    return view('kiosk.receipt-view', ['receipt' => $receipt]);
}

public function enterByCardnumber(Request $request)
{
    $request->validate(['cardnumber' => 'required|string']);

    $cardnumber = trim($request->input('cardnumber'));
    // Set by scan() only for real tag taps, so it cannot be faked from the browser
    $scanned = (bool) Cache::pull('kiosk.rfid_scan.' . $cardnumber);

    if (! $scanned && ! config('kiosk.allow_manual_entry')) {
        $this->activityLogService->log(
            action: 'manual_entry',
            status: 'failed',
            message: 'Manual card number entry is switched off.'
        );

        return back()->withErrors([
            'cardnumber' => 'Please tap your card on the reader.',
        ]);
    }

    $loginAction = $scanned ? 'rfid_login' : 'manual_entry';

    try {
        $kohaPatron = $this->kohaService->getPatronByCardnumber($cardnumber);

        if (! $kohaPatron) {
            $this->activityLogService->log(
                action: $loginAction,
                status: 'failed',
                message: 'Patron not found.'
            );

            return back()->withErrors([
                'cardnumber' => 'Patron not found.',
            ]);
        }

        $patronId = (int) ($kohaPatron['patron_id'] ?? 0);
        $checkouts = $this->kohaService->getPatronCheckouts($patronId);
    } catch (\Throwable $e) {
\Illuminate\Support\Facades\Log::error('Koha checkout failed: ' . $e->getMessage());
        $this->activityLogService->log(
            action: $loginAction,
            status: 'failed',
            message: 'Koha service unavailable. Please try again later.'
        );

        return back()->withErrors([
            'cardnumber' => 'Koha service unavailable. Please try again later.',
        ]);
    }
    $balance = $this->kohaService->getPatronBalance($patronId);
    $firstname = $kohaPatron['firstname'] ?? '';
    $surname = $kohaPatron['surname'] ?? '';
    $name = trim("{$firstname} {$surname}");
    if (empty($name)) {
        $name = $kohaPatron['cardnumber'] ?? 'Patron';
    }

    $borrowedBooks = $this->formatCheckouts($checkouts);

    $patronIdStr = (string) ($kohaPatron['patron_id'] ?? $kohaPatron['cardnumber'] ?? '');

    $patron = [
        'patron_id' => $patronIdStr,
        'cardnumber' => $kohaPatron['cardnumber'] ?? '',
	'category_code' => $kohaPatron['category_id'] ?? $kohaPatron['categorycode'] ?? null,
        'name' => $name,
        'status' => \App\Support\PatronStatus::from($kohaPatron),
        'expiry_date' => $kohaPatron['expiry_date'] ?? null,
        'restricted' => (bool) ($kohaPatron['restricted'] ?? false),
        'balance' => $balance,
        'borrowed_books' => $borrowedBooks,
        'recent_activity' => [],
    ];

    
    // Another patron tapped while a session was open: close the old session completely
    $previous = Session::get('kiosk_patron');
    $previousId = (string) ($previous['patron_id'] ?? '');
    $isSwitch = $previous && $previousId !== '' && $previousId !== $patronIdStr;

    if ($isSwitch) {
        Session::flush();
    }
    Session::regenerate();
    Cache::forget('kiosk.pending_scan');
    Session::put('kiosk_patron', $patron);
    Session::put('kiosk_last_activity', now());


    $this->activityLogService->log(
        action: $loginAction,
        status: 'success',
        patronId: $patronIdStr,
        message: "Patron {$name} entered successfully."
    );

    if ($isSwitch) {
        $this->activityLogService->log(
            action: 'session_switched',
            status: 'success',
            patronId: $previousId,
            message: 'Session closed: another card was tapped.'
        );
    }

    return redirect()->route('kiosk.dashboard');
}




    public function dashboard()
    {
        $patron = Session::get('kiosk_patron');

        if (! $patron) {
            return redirect()->route('kiosk.welcome');
        }

                $dueSoonCount = 0;
        $overdueCount = 0;

        foreach ($patron['borrowed_books'] ?? [] as $book) {
            if (empty($book['due'])) {
                continue;
            }

            try {
                $due = \Illuminate\Support\Carbon::parse($book['due']);
            } catch (\Throwable $e) {
                continue;
            }

            if ($due->copy()->endOfDay()->isPast()) {
                $overdueCount++;
            } elseif ($due->copy()->startOfDay()->lte(now()->addDays(3)->startOfDay())) {
                $dueSoonCount++;
            }
        }

        $patronId = (string) ($patron['patron_id'] ?? '');

        $recentActivities = ActivityLog::where('patron_id', $patronId)
    ->where('status', 'success')
    ->whereIn('action', ['borrow', 'return', 'renew'])
    ->latest()
->where('created_at', '>=', now()->subDays(30))
    ->take(30)
    ->get();
        // Work out the book title for each activity row
        $loanTitles = collect($patron['borrowed_books'] ?? [])
            ->mapWithKeys(fn ($b) => [strtolower((string) ($b['barcode'] ?? '')) => $b['title'] ?? null])
            ->filter();

        $activityTitles = [];

        foreach ($recentActivities as $activity) {
            $title = null;

            // 1. Title saved with the log entry, e.g. "Borrowed: Essentials of Physical Chemistry"
            if (str_contains((string) $activity->message, ': ')) {
                $title = \Illuminate\Support\Str::after($activity->message, ': ');
            }

            // 2. A book that is still on loan
            $title = $title ?: ($loanTitles[strtolower((string) $activity->barcode)] ?? null);

            // 3. Ask Koha (remembered), mainly for old rows and for books already returned
            if (! $title && $activity->item_id) {
                $title = $this->kohaService->getItemTitle((int) $activity->item_id);
            }

            $activityTitles[$activity->id] = $title;
        }

        return view('kiosk.dashboard', [
            'patron' => $patron,
            'dueSoonCount' => $dueSoonCount,
'overdueCount' => $overdueCount,
            'recentActivities' => $recentActivities,
            'activityTitles' => $activityTitles,
        ]);
    }

    public function printReceipt()
{
    $receipt = Session::get('kiosk_last_receipt');

    if (! $receipt) {
        return redirect()->route('kiosk.dashboard');
    }

    return view('kiosk.receipt', ['receipt' => $receipt]);
}

public function receiptPdf()
{
    $receipt = Session::get('kiosk_last_receipt');

    if (! $receipt) {
        abort(404);
    }

    // 58mm width, matching the Xprinter XP-58IIL. Height is a fixed, generous
    // allowance for a prototype - DomPDF needs a fixed page size, so this isn't
    // true continuous-roll printing. That would need raw ESC/POS output instead
    // of a PDF, which is a bigger change for later if needed.
        $widthMm = 58;

    ['lines' => $lines, 'failed' => $failedCount] = \App\Support\ReceiptLines::from($receipt);
    $isBorrow = ($receipt['type'] ?? '') === 'borrow';

    // DomPDF needs a fixed page size, so estimate it from the content.
    // 62 mm covers the header, patron details and footer; each book adds its rows
    // (long titles wrap, hence the division by 30 characters) plus its divider.
    $mm = 62 + ($failedCount > 0 ? 6 : 0);

    foreach ($lines as $line) {
        $rows = max(1, (int) ceil(mb_strlen((string) ($line['title'] ?? '')) / 30))
            + (empty($line['author']) ? 0 : max(1, (int) ceil(mb_strlen((string) $line['author']) / 30)))
            + 1                                                              // barcode
            + ($isBorrow && ! empty($line['due_date']) ? 1 : 0);             // due date

        $mm += $rows * 3.6 + 3;
    }

    $heightMm = (int) ceil($mm + 8);
    $widthPt = $widthMm * 2.8346;
    $heightPt = $heightMm * 2.8346;

    $pdf = Pdf::loadView('kiosk.receipt-pdf', [
            'receipt' => $receipt,
            'lines' => $lines,
            'failedCount' => $failedCount,
        ])
        ->setPaper([0, 0, $widthPt, $heightPt]);

    $pdf->render();
    $output = $pdf->output();

    $filename = 'receipt-' . ($receipt['patron_id'] ?? 'unknown') . '-' . now()->format('Ymd-His') . '.pdf';

    Storage::disk('local')->put('receipts/' . $filename, $output);
    $disposition = request()->boolean('download') ? 'attachment' : 'inline';
    return response($output, 200)
        ->header('Content-Type', 'application/pdf')
                ->header('Content-Disposition', $disposition . '; filename="' . $filename . '"');
}

    public function showBorrow()
    {
        if (! Session::has('kiosk_patron')) {
            return redirect()->route('kiosk.welcome')->withErrors([
                'uid' => 'Please scan your RFID card first.',
            ]);
        }

        return view('kiosk.borrow', [
            'patron' => Session::get('kiosk_patron'),
        ]);
    }

    public function lookupBorrowItem(Request $request)
    {
        if (! Session::has('kiosk_patron')) {
            return redirect()->route('kiosk.welcome')->withErrors([
                'uid' => 'Please scan your RFID card first.',
            ]);
        }

        $request->validate(['barcode' => 'required|string']);

        $barcode = trim($request->input('barcode'));
        $patron = Session::get('kiosk_patron');
        $patronId = $patron['patron_id'] ?? null;

        try {
            $item = $this->kohaService->getItemByBarcode($barcode);
        } catch (\Throwable $e) {
            $this->activityLogService->log(
                action: 'borrow',
                status: 'failed',
                patronId: $patronId,
                message: 'Unable to retrieve book information. Please try again.',
                barcode: $barcode
            );

            return back()->withErrors([
                'barcode' => 'Unable to retrieve book information. Please try again.',
            ]);
        }

        if (! $item) {
            $this->activityLogService->log(
                action: 'borrow',
                status: 'failed',
                patronId: $patronId,
                message: 'Book not found.',
                barcode: $barcode
            );

            return back()->withErrors([
                'barcode' => 'Book not found.',
            ]);
        }

        if ($this->isItemUnavailable($item)) {
            $itemId = (int) ($item['item_id'] ?? 0);

            $this->activityLogService->log(
                action: 'borrow',
                status: 'failed',
                patronId: $patronId,
                message: 'This book is currently unavailable.',
                barcode: $barcode,
                itemId: $itemId
            );

            return back()->withErrors([
                'barcode' => 'This book is currently unavailable.',
            ]);
        }

        Session::put('kiosk_borrow_item', $item);

        return redirect()->route('kiosk.borrow.confirm');
    }
public function showSuccess()
{
    $receipt = Session::get('kiosk_last_receipt');

    if (! $receipt || ! Session::has('kiosk_patron')) {
        return redirect()->route('kiosk.dashboard');
    }

    $items = collect($receipt['items'] ?? []);

    if ($items->isNotEmpty() && $items->where('ok', true)->isEmpty()) {
        return view('kiosk.failure', ['receipt' => $receipt]);
    }

    return view('kiosk.success', ['receipt' => $receipt]);
}

    public function showConfirmBorrow()
    {
        if (! Session::has('kiosk_patron')) {
            return redirect()->route('kiosk.welcome')->withErrors([
                'uid' => 'Please scan your RFID card first.',
            ]);
        }

        if (! Session::has('kiosk_borrow_item')) {
            return redirect()->route('kiosk.borrow')->withErrors([
                'barcode' => 'Book not found.',
            ]);
        }

        return view('kiosk.borrow-confirm', [
            'patron' => Session::get('kiosk_patron'),
            'item' => Session::get('kiosk_borrow_item'),
        ]);
    }

    public function confirmBorrow()
    {
        if (! Session::has('kiosk_patron')) {
            return redirect()->route('kiosk.welcome')->withErrors([
                'uid' => 'Please scan your RFID card first.',
            ]);
        }

        if (! Session::has('kiosk_borrow_item')) {
            return redirect()->route('kiosk.borrow')->withErrors([
                'barcode' => 'Book not found.',
            ]);
        }

        $patron = Session::get('kiosk_patron');
        $item = Session::get('kiosk_borrow_item');

        $patronId = (int) ($patron['patron_id'] ?? 0);
        $patronIdStr = (string) $patronId;
        $itemId = (int) ($item['item_id'] ?? 0);
        $barcode = $item['barcode'] ?? null;

        try {
            $checkoutResult = $this->kohaService->checkoutItem($patronId, $itemId);
        } catch (\Throwable $e) {
            $this->activityLogService->log(
                action: 'borrow',
                status: 'failed',
                patronId: $patronIdStr,
                message: 'Unable to borrow this book. Please try again.',
                barcode: $barcode,
                itemId: $itemId
            );

            return redirect()->route('kiosk.borrow')->withErrors([
                'barcode' => 'Unable to borrow this book. Please try again.',
            ]);
        }

        Session::forget('kiosk_borrow_item');

        $this->activityLogService->log(
            action: 'borrow',
            status: 'success',
            patronId: $patronIdStr,
            message: 'Book borrowed successfully.',
            barcode: $barcode,
            itemId: $itemId
        );

        Session::put('kiosk_last_receipt', [
            'type' => 'borrow',
            'patron_name' => $patron['name'] ?? '',
            'patron_id' => $patronIdStr,
            'title' => $item['biblio']['title'] ?? $item['title'] ?? 'Unknown title',
            'author' => $item['biblio']['author'] ?? $item['author'] ?? null,
            'barcode' => $barcode,
            'due_date' => $checkoutResult['due_date'] ?? null,
            'timestamp' => now(),
        ]);

        try {
            $checkouts = $this->kohaService->getPatronCheckouts($patronId);
            $patron['borrowed_books'] = $this->formatCheckouts($checkouts);
            Session::put('kiosk_patron', $patron);
        } catch (\Throwable $e) {
            // Keep existing patron data if re-fetching checkouts fails
        }

        return redirect()->route('kiosk.success');
    }

    public function cancelBorrow()
    {
        Session::forget('kiosk_borrow_item');

        return redirect()->route('kiosk.borrow');
    }

    public function showReturn()
    {
        if (! Session::has('kiosk_patron')) {
            return redirect()->route('kiosk.welcome')->withErrors([
                'uid' => 'Please scan your RFID card first.',
            ]);
        }

        return view('kiosk.return', [
            'patron' => Session::get('kiosk_patron'),
        ]);
    }

    public function lookupReturnItem(Request $request)
    {
        if (! Session::has('kiosk_patron')) {
            return redirect()->route('kiosk.welcome')->withErrors([
                'uid' => 'Please scan your RFID card first.',
            ]);
        }

        $request->validate(['barcode' => 'required|string']);

        $barcode = trim($request->input('barcode'));
        $patron = Session::get('kiosk_patron');
        $patronId = $patron['patron_id'] ?? null;

        try {
            $item = $this->kohaService->getItemByBarcode($barcode);
        } catch (\Throwable $e) {
            $this->activityLogService->log(
                action: 'return',
                status: 'failed',
                patronId: $patronId,
                message: 'Unable to retrieve book information. Please try again.',
                barcode: $barcode
            );

            return back()->withErrors([
                'barcode' => 'Unable to retrieve book information. Please try again.',
            ]);
        }

        if (! $item) {
            $this->activityLogService->log(
                action: 'return',
                status: 'failed',
                patronId: $patronId,
                message: 'Book not found.',
                barcode: $barcode
            );

            return back()->withErrors([
                'barcode' => 'Book not found.',
            ]);
        }

        $borrowedBooks = $patron['borrowed_books'] ?? [];

        $isBorrowedByPatron = collect($borrowedBooks)->contains(function ($book) use ($barcode, $item) {
            $bookBarcode = $book['barcode'] ?? null;
            $bookItemId = $book['raw']['item_id'] ?? $book['item_id'] ?? null;

            return ($bookBarcode && strtolower($bookBarcode) === strtolower($barcode))
                || ($bookItemId && (int) $bookItemId === (int) ($item['item_id'] ?? 0));
        });

        if (! $isBorrowedByPatron) {
            $itemId = (int) ($item['item_id'] ?? 0);

            $this->activityLogService->log(
                action: 'return',
                status: 'failed',
                patronId: $patronId,
                message: 'This book is not currently borrowed on your account.',
                barcode: $barcode,
                itemId: $itemId
            );

            return back()->withErrors([
                'barcode' => 'This book is not currently borrowed on your account.',
            ]);
        }

        Session::put('kiosk_return_item', $item);

        return redirect()->route('kiosk.return.confirm');
    }

    public function showConfirmReturn()
    {
        if (! Session::has('kiosk_patron')) {
            return redirect()->route('kiosk.welcome')->withErrors([
                'uid' => 'Please scan your RFID card first.',
            ]);
        }

        if (! Session::has('kiosk_return_item')) {
            return redirect()->route('kiosk.return')->withErrors([
                'barcode' => 'Book not found.',
            ]);
        }

        return view('kiosk.return-confirm', [
            'patron' => Session::get('kiosk_patron'),
            'item' => Session::get('kiosk_return_item'),
        ]);
    }

    public function confirmReturn()
    {
        if (! Session::has('kiosk_patron')) {
            return redirect()->route('kiosk.welcome')->withErrors([
                'uid' => 'Please scan your RFID card first.',
            ]);
        }

        if (! Session::has('kiosk_return_item')) {
            return redirect()->route('kiosk.return')->withErrors([
                'barcode' => 'Book not found.',
            ]);
        }

        $patron = Session::get('kiosk_patron');
        $item = Session::get('kiosk_return_item');

        $patronIdStr = (string) ($patron['patron_id'] ?? '');
        $itemId = (int) ($item['item_id'] ?? 0);
        $barcode = $item['barcode'] ?? null;

                try {
            $this->kohaService->checkinItem($itemId, $barcode);
        } catch (\Throwable $e) {
            $this->activityLogService->log(
                action: 'return',
                status: 'failed',
                patronId: $patronIdStr,
                message: 'Return failed: ' . $e->getMessage(),
                barcode: $barcode,
                itemId: $itemId
            );

            return redirect()->route('kiosk.return')->withErrors([
                'barcode' => 'The book could not be returned: ' . $e->getMessage(),
            ]);
        }

        Session::forget('kiosk_return_item');

        $this->activityLogService->log(
            action: 'return',
            status: 'success',
            patronId: $patronIdStr,
            message: 'Book returned successfully.',
            barcode: $barcode,
            itemId: $itemId
        );

        Session::put('kiosk_last_receipt', [
            'type' => 'return',
            'patron_name' => $patron['name'] ?? '',
            'patron_id' => $patronIdStr,
            'title' => $item['biblio']['title'] ?? $item['title'] ?? 'Unknown title',
            'author' => $item['biblio']['author'] ?? $item['author'] ?? null,
            'barcode' => $barcode,
            'due_date' => null,
            'timestamp' => now(),
        ]);
// Refresh the patron's borrowed list so the dashboard updates right away
$patronId = (int) ($patron['patron_id'] ?? 0);

try {
    $checkouts = $this->kohaService->getPatronCheckouts($patronId);
    $patron['borrowed_books'] = $this->formatCheckouts($checkouts);
} catch (\Throwable $e) {
    // Koha unreachable: keep the existing list and fall through to the local removal below
}

// Safety net: make sure the returned book is gone even if Koha's list lags behind
if (! empty($barcode)) {
    $patron['borrowed_books'] = array_values(array_filter(
        $patron['borrowed_books'] ?? [],
        fn ($b) => strtolower((string) ($b['barcode'] ?? '')) !== strtolower((string) $barcode)
    ));
}

Session::put('kiosk_patron', $patron);

        return redirect()->route('kiosk.success');    }

    public function cancelReturn()
    {
        Session::forget('kiosk_return_item');

        return redirect()->route('kiosk.dashboard');
    }

    public function logout()
{
    Session::invalidate();
    Session::regenerateToken();
    Session::forget('kiosk_verification_capture_borrow');
    Session::forget('kiosk_verification_capture_return');
    Cache::forget('kiosk.pending_scan');

    return redirect()->route('kiosk.welcome');
}
public function readerStatus(Request $request)
{
    $expected = (string) config('services.kiosk.token');
    abort_unless(
        $expected !== '' && hash_equals($expected, (string) $request->header('X-Kiosk-Token')),
        401
    );

    Cache::put('kiosk.reader', ['connected' => (bool) $request->input('connected')], 30);

    return response()->noContent();
}

public function readerOnline()
{
    $reader = Cache::get('kiosk.reader');

    return response()->json(['online' => (bool) ($reader['connected'] ?? false)]);
}

    protected function isItemUnavailable(array $item): bool
    {
        if (! empty($item['checked_out']) || ! empty($item['onloan'])) {
            return true;
        }

        if (! empty($item['notforloan']) && (int) $item['notforloan'] > 0) {
            return true;
        }

        if (! empty($item['withdrawn']) && (int) $item['withdrawn'] > 0) {
            return true;
        }

        if (! empty($item['itemlost']) && (int) $item['itemlost'] > 0) {
            return true;
        }

        $status = strtolower($item['status'] ?? '');
        if ($status === 'checked out' || $status === 'unavailable' || $status === 'on loan') {
            return true;
        }

        return false;
    }

    protected function formatCheckouts(array $checkouts): array
    {
        return array_map(function ($checkout) {
            $title = $checkout['item']['biblio']['title']
                ?? $checkout['item']['title']
                ?? $checkout['title']
                ?? $checkout['item']['biblio_title']
                ?? 'Unknown title';

            $author = $checkout['item']['biblio']['author']
                ?? $checkout['item']['author']
                ?? $checkout['author']
                ?? $checkout['item']['biblio_author']
                ?? 'Unknown author';

            $due = $checkout['due_date']
                ?? $checkout['due']
                ?? null;

            $barcode = $checkout['item']['barcode']
                ?? $checkout['barcode']
                ?? 'N/A';

            $checkoutDate = $checkout['issuedate']
                ?? $checkout['checkout_date']
                ?? null;

            return [
                'title' => $title,
                'author' => $author,
                'due' => $due,
                'barcode' => $barcode,
                'checkout_date' => $checkoutDate,
                'raw' => $checkout,
            ];
        }, $checkouts);
    }
}