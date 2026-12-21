<div class="min-w-0 space-y-4">
    <div class="grid gap-4 lg:grid-cols-4">
        <x-card>
            <p class="text-sm text-slate-500">Patient</p>
            <p class="font-semibold">{{ $invoice->patient?->first_name }} {{ $invoice->patient?->last_name }}</p>
        </x-card>
        <x-card>
            <p class="text-sm text-slate-500">Patient Amount</p>
            <p class="font-semibold">{{ number_format($invoice->patient_amount, 2) }}</p>
        </x-card>
        <x-card>
            <p class="text-sm text-slate-500">Paid</p>
            <p class="font-semibold">{{ number_format($invoice->paid_amount, 2) }}</p>
        </x-card>
        <x-card>
            <p class="text-sm text-slate-500">Balance</p>
            <p class="font-semibold">{{ number_format($invoice->balance_amount, 2) }}</p>
        </x-card>
    </div>

    <x-card class="min-w-0">
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <h3 class="font-semibold">Invoice Items</h3>
            <div class="flex flex-wrap gap-2">
                <a href="{{ route('billing.invoices.print', $invoice) }}" class="rounded-md border border-slate-300 px-3 py-2 text-sm dark:border-slate-700">Print</a>
                @can('create', \App\Models\Payment::class)
                    <button type="button" wire:click="openPaymentModal" class="rounded-md bg-primary px-3 py-2 text-sm font-semibold text-white">Receive Payment</button>
                @endcan
            </div>
        </div>

        @php
            $medicineFinancials = $invoice->items->mapWithKeys(fn ($item) => [
                $item->id => $item->prescriptionItem
                    ? app(\App\Services\MedicineFinancialClearanceService::class)->forItem($item->prescriptionItem)
                    : null,
            ]);
        @endphp

        <div class="mt-3 min-w-0 space-y-3 lg:hidden" data-invoice-item-cards>
            @foreach($invoice->items as $item)
                @php
                    $medicineFinancial = $medicineFinancials[$item->id];
                @endphp
                <article wire:key="invoice-item-card-{{ $item->id }}" class="min-w-0 rounded-lg border border-slate-200 p-3 text-sm text-slate-900 [overflow-wrap:anywhere] dark:border-slate-700 dark:text-slate-100">
                    <h4 class="font-semibold">{{ $item->description_snapshot ?? $item->description }}</h4>
                    <dl class="mt-3 grid min-w-0 grid-cols-1 gap-3 sm:grid-cols-2">
                        @foreach([
                            'Quantity' => $item->quantity,
                            'Unit price' => number_format((float) ($medicineFinancial['billed_unit_price'] ?? $item->unit_price), 2),
                            'Gross' => number_format($item->gross_amount ?: $item->total_amount, 2),
                            'Patient amount' => number_format($item->patient_amount, 2),
                            'Paid amount' => number_format($item->paid_amount, 2),
                            'Balance' => number_format(max(0, (float) $item->patient_amount - (float) $item->paid_amount), 2),
                            'Covered quantity' => $medicineFinancial
                                ? rtrim(rtrim($medicineFinancial['paid_quantity'], '0'), '.').' / '.rtrim(rtrim($medicineFinancial['prescribed_quantity'], '0'), '.')
                                : '—',
                            'Insurance' => number_format($item->insurance_amount, 2),
                            'Financial status' => $medicineFinancial && (float) $medicineFinancial['paid_quantity'] > 0 && ! $medicineFinancial['financially_cleared'] ? 'Partially Paid' : $item->status,
                        ] as $label => $value)
                            <div class="min-w-0">
                                <dt class="text-xs font-medium text-slate-600 dark:text-slate-300">{{ $label }}</dt>
                                <dd class="mt-1">{{ $value }}</dd>
                            </div>
                        @endforeach
                    </dl>
                    @if($item->prescriptionItem)
                        <x-medication-directions :item="$item->prescriptionItem" />
                    @endif
                </article>
            @endforeach
        </div>

        <div class="mt-3 hidden overflow-x-auto lg:block" data-invoice-item-table>
            <table class="min-w-full text-sm">
                <thead class="text-left text-xs uppercase text-slate-500">
                    <tr>
                        <th class="px-3 py-2">Item</th>
                        <th class="px-3 py-2">Qty</th>
                        <th class="px-3 py-2">Gross</th>
                        <th class="px-3 py-2">Patient</th>
                        <th class="px-3 py-2">Paid</th>
                        <th class="px-3 py-2">Balance</th>
                        <th class="px-3 py-2">Covered Qty</th>
                        <th class="px-3 py-2">Insurance</th>
                        <th class="px-3 py-2">Status</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($invoice->items as $item)
                        @php
                            $medicineFinancial = $medicineFinancials[$item->id];
                        @endphp
                        <tr class="border-t border-slate-100 dark:border-slate-800">
                            <td class="px-3 py-2">{{ $item->description_snapshot ?? $item->description }}@if($medicineFinancial)<div class="text-xs text-slate-500">Unit price: {{ number_format((float) $medicineFinancial['billed_unit_price'], 2) }}</div>@endif@if($item->prescriptionItem)<x-medication-directions :item="$item->prescriptionItem" />@endif</td>
                            <td class="px-3 py-2">{{ $item->quantity }}</td>
                            <td class="px-3 py-2">{{ number_format($item->gross_amount ?: $item->total_amount, 2) }}</td>
                            <td class="px-3 py-2">{{ number_format($item->patient_amount, 2) }}</td>
                            <td class="px-3 py-2">{{ number_format($item->paid_amount, 2) }}</td>
                            <td class="px-3 py-2">{{ number_format(max(0, (float) $item->patient_amount - (float) $item->paid_amount), 2) }}</td>
                            <td class="px-3 py-2">@if($medicineFinancial){{ rtrim(rtrim($medicineFinancial['paid_quantity'], '0'), '.') }} / {{ rtrim(rtrim($medicineFinancial['prescribed_quantity'], '0'), '.') }}@else—@endif</td>
                            <td class="px-3 py-2">{{ number_format($item->insurance_amount, 2) }}</td>
                            <td class="px-3 py-2">{{ $medicineFinancial && (float) $medicineFinancial['paid_quantity'] > 0 && ! $medicineFinancial['financially_cleared'] ? 'Partially Paid' : $item->status }}
                                @isset($refundable[$item->id])
                                    <button type="button" wire:click="openRefund({{ $item->id }})" class="mt-1 inline-flex items-center gap-1 whitespace-nowrap rounded-md border border-rose-300 px-2 py-1 text-xs font-semibold text-rose-700 hover:bg-rose-50 dark:border-rose-800 dark:text-rose-300 dark:hover:bg-rose-950/40"><x-lucide-undo-2 class="h-3.5 w-3.5" /> Rudisha pesa</button>
                                @endisset
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </x-card>

    <x-card>
        <h3 class="font-semibold">Payments and Receipts</h3>
        <div class="mt-3 divide-y divide-slate-100 dark:divide-slate-800">
            @forelse($invoice->payments as $payment)
                @php
                    $paymentReceipt = $invoice->receipts->firstWhere('payment_id', $payment->id);
                @endphp
                <div class="flex items-center justify-between gap-3 py-3 text-sm">
                    <span class="min-w-0">{{ $payment->payment_number }} - {{ $payment->method?->name }}@if($paymentReceipt)<span class="block text-xs text-slate-500">{{ $paymentReceipt->receipt_number }}</span>@endif</span>
                    <span class="flex items-center gap-3">
                        <span class="tabular-nums">{{ number_format($payment->amount, 2) }}</span>
                        @if($paymentReceipt && auth()->user()?->can('print', $paymentReceipt))
                            <a href="{{ route('billing.receipts.print', $paymentReceipt) }}" target="_blank" rel="noopener" class="inline-flex items-center gap-1 rounded-md border border-slate-300 px-2 py-1 text-xs font-semibold hover:bg-slate-50 dark:border-slate-700 dark:hover:bg-slate-800"><x-lucide-printer class="h-3.5 w-3.5" /> Risiti</a>
                        @endif
                    </span>
                </div>
            @empty
                <p class="py-6 text-sm text-slate-500">Hakuna malipo.</p>
            @endforelse
            @foreach($invoiceRefunds as $invoiceRefund)
                <div class="flex items-center justify-between gap-3 py-3 text-sm text-rose-700 dark:text-rose-300">
                    <span class="min-w-0">{{ $invoiceRefund->refund_number }} - Pesa iliyorudishwa<span class="block text-xs text-slate-500">{{ $invoiceRefund->itemSummary()['item'] }} · {{ $invoiceRefund->reason }}</span></span>
                    <span class="flex items-center gap-3">
                        <span class="tabular-nums">-{{ number_format($invoiceRefund->amount, 2) }}</span>
                        <a href="{{ route('billing.refunds.print', $invoiceRefund) }}" target="_blank" rel="noopener" class="inline-flex items-center gap-1 rounded-md border border-slate-300 px-2 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-800"><x-lucide-printer class="h-3.5 w-3.5" /> Risiti</a>
                    </span>
                </div>
            @endforeach
        </div>
    </x-card>

    @if($refundItem)
        @php
            $refundQty = (float) $refundItem->quantity;
            $refundUnit = $refundQty > 0 ? (float) $refundItem->patient_amount / $refundQty : 0;
        @endphp
        <x-modal :show="true" title="Rudisha pesa" close="closeRefund" maxWidth="md">
            <form wire:submit="refund" wire:confirm="Thibitisha kurudisha pesa kwa mgonjwa?" class="space-y-4" x-data="{ qty: $wire.entangle('refundQuantity'), unit: {{ $refundUnit }} }">
                <div class="rounded-lg bg-slate-50 p-3 text-sm dark:bg-slate-800/60">
                    <p class="font-semibold text-slate-900 dark:text-slate-100">{{ $refundItem->description_snapshot ?? $refundItem->description }}</p>
                    <p class="text-slate-500">Imelipiwa leo: TSh {{ number_format($refundable[$refundItem->id] ?? 0, 2) }} · Idadi: {{ rtrim(rtrim(number_format($refundQty, 3, '.', ''), '0'), '.') }}</p>
                </div>
                <div>
                    <label for="refund-quantity" class="text-sm font-medium text-slate-700 dark:text-slate-200">Idadi inayorudishwa</label>
                    <input id="refund-quantity" type="number" min="1" step="any" max="{{ $refundQty }}" x-model="qty" class="mt-1 w-full rounded-md border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-900">
                    @error('refundQuantity')<p class="mt-1 text-sm text-rose-600">{{ $message }}</p>@enderror
                </div>
                <p class="text-sm">Pesa ya kurudisha: <span class="font-semibold" x-text="'TSh ' + Math.round((parseFloat(qty) || 0) * unit).toLocaleString()"></span></p>
                <div>
                    <label for="refund-reason" class="text-sm font-medium text-slate-700 dark:text-slate-200">Sababu</label>
                    <textarea id="refund-reason" wire:model="refundReason" rows="2" placeholder="Mfano: kipimo negative, dawa haikuhitajika" class="mt-1 w-full rounded-md border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-900"></textarea>
                    @error('refundReason')<p class="mt-1 text-sm text-rose-600">{{ $message }}</p>@enderror
                </div>
                <div class="flex justify-end gap-2">
                    <x-secondary-button type="button" wire:click="closeRefund">Acha</x-secondary-button>
                    <button type="submit" wire:loading.attr="disabled" class="inline-flex items-center gap-1.5 rounded-md bg-rose-600 px-3 py-2 text-sm font-semibold text-white hover:bg-rose-700 disabled:opacity-60"><x-lucide-undo-2 class="h-4 w-4" /> Rudisha pesa</button>
                </div>
            </form>
        </x-modal>
    @endif

    @php
        $receiptToPrint = ($receiptToPrintId ?? null) ? $invoice->receipts->firstWhere('id', $receiptToPrintId) : null;
        // Several patients registered and paid at once (a service with quantity > 1, no medicine):
        // print one receipt per patient by default.
        $severalPatients = $invoice->items->contains(fn ($item) => (float) $item->quantity > 1)
            && $invoice->items->every(fn ($item) => $item->item_type !== 'medicine');
    @endphp
    @if($receiptToPrint)
        <x-modal :show="true" title="Print risiti" close="closeReceiptModal" maxWidth="md">
            <div
                x-data="{
                    paper: (() => { try { return localStorage.getItem('ticketPaper') || '80'; } catch (e) { return '80'; } })(),
                    choose(size) { this.paper = size; try { localStorage.setItem('ticketPaper', size); } catch (e) {} },
                    split: (() => { try { return localStorage.getItem('receiptSplit') !== '0'; } catch (e) { return true; } })(),
                    toggleSplit() { this.split = ! this.split; try { localStorage.setItem('receiptSplit', this.split ? '1' : '0'); } catch (e) {} },
                    each: @js($severalPatients),
                    print() { window.open(@js(route('billing.receipts.print', $receiptToPrint)) + '?paper=' + this.paper + '&split=' + (this.split ? '1' : '0') + '&each=' + (this.each ? '1' : '0'), 'payment-receipt', 'width=420,height=720'); },
                }"
                class="space-y-5"
            >
                <div class="rounded-lg border-2 border-dashed border-emerald-300 p-5 text-center dark:border-emerald-800">
                    <p class="text-xs font-semibold uppercase tracking-wide text-emerald-700 dark:text-emerald-300">Malipo yamepokelewa</p>
                    <p class="mt-1 text-3xl font-extrabold tabular-nums text-slate-900 dark:text-slate-100">TSh {{ number_format((float) $receiptToPrint->amount, 2) }}</p>
                    <p class="mt-2 text-sm text-slate-500">{{ $receiptToPrint->receipt_number }} · {{ $invoice->patient?->fullName() }}</p>
                    <p class="mt-2 text-sm font-medium text-slate-700 dark:text-slate-200">Mpe mgonjwa risiti hii aipeleke Maabara, Famasi au Procedure.</p>
                </div>
                <div>
                    <p class="text-sm font-medium text-slate-700 dark:text-slate-200">Ukubwa wa karatasi ya printer</p>
                    <div class="mt-2 grid grid-cols-2 gap-3">
                        @foreach(['80' => '80mm', '58' => '58mm'] as $size => $label)
                            <button type="button" x-on:click="choose('{{ $size }}')"
                                :class="paper === '{{ $size }}' ? 'border-primary bg-primary/5 text-primary' : 'border-slate-200 text-slate-700 dark:border-slate-700 dark:text-slate-200'"
                                class="rounded-lg border-2 px-4 py-3 text-sm font-semibold">{{ $label }}</button>
                        @endforeach
                    </div>
                </div>
                <label class="flex cursor-pointer items-start gap-3 rounded-lg border border-slate-200 p-3 dark:border-slate-700">
                    <input type="checkbox" class="mt-0.5 h-4 w-4 rounded border-slate-300 text-primary focus:ring-primary" :checked="split" x-on:change="toggleSplit()">
                    <span class="text-sm">
                        <span class="block font-medium text-slate-800 dark:text-slate-100">Gawanya risiti kwa idara</span>
                        <span class="block text-xs text-slate-500">Kipande tofauti cha Maabara, Famasi na Procedure, kila idara ibaki na chake.</span>
                    </span>
                </label>
                @if($severalPatients)
                <label class="flex cursor-pointer items-start gap-3 rounded-lg border border-slate-200 p-3 dark:border-slate-700">
                    <input type="checkbox" class="mt-0.5 h-4 w-4 rounded border-slate-300 text-primary focus:ring-primary" x-model="each">
                    <span class="text-sm">
                        <span class="block font-medium text-slate-800 dark:text-slate-100">Risiti kwa kila mgonjwa</span>
                        <span class="block text-xs text-slate-500">Wateja wamelipiwa kwa pamoja: risiti {{ (int) $invoice->items->sum('quantity') }}, kila moja na jina la huduma na bei yake.</span>
                    </span>
                </label>
                @endif
                <div class="flex flex-col-reverse gap-2 border-t border-slate-200 pt-4 dark:border-slate-700 sm:flex-row sm:justify-between">
                    <x-secondary-button type="button" wire:click="closeReceiptModal">Funga</x-secondary-button>
                    <x-primary-button type="button" x-on:click="print(); $wire.finishReceiptPrint()"><x-lucide-printer class="h-4 w-4" /> Print risiti</x-primary-button>
                </div>
            </div>
        </x-modal>
    @endif

    @if($showPaymentModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/60 p-4" role="dialog" aria-modal="true">
            <div class="max-h-[90vh] w-full max-w-4xl overflow-y-auto rounded-md bg-white p-5 shadow-xl dark:bg-card-dark">
                <div class="mb-4 flex items-center justify-between gap-3">
                    <h3 class="font-semibold">Receive Payment</h3>
                    <button type="button" wire:click="closePaymentModal" class="rounded-md p-2 hover:bg-slate-100 dark:hover:bg-slate-800">
                        <x-lucide-x class="h-5 w-5" />
                    </button>
                </div>

                <form wire:submit="confirmPayment" class="space-y-4">
                    @error('payment')
                        <p class="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-900/60 dark:bg-red-950/30 dark:text-red-300">{{ $message }}</p>
                    @enderror

                    <div class="grid grid-cols-2 gap-3 rounded-md bg-slate-50 p-3 text-sm dark:bg-slate-900">
                        <div><span class="block text-xs text-slate-500">Invoice total</span><strong>{{ number_format($invoice->patient_amount, 2) }}</strong></div>
                        <div><span class="block text-xs text-slate-500">Previously paid</span><strong>{{ number_format($invoice->paid_amount, 2) }}</strong></div>
                        <div><span class="block text-xs text-slate-500">Payment now</span><strong>{{ number_format((float) $amount, 2) }}</strong></div>
                        <div><span class="block text-xs text-slate-500">Remaining balance</span><strong>{{ number_format(max(0, (float) $invoice->balance_amount - (float) $amount), 2) }}</strong></div>
                    </div>

                    <div>
                        <div class="mb-2 flex flex-wrap items-baseline justify-between gap-2">
                            <p class="text-sm font-semibold">Chagua huduma zinazolipiwa sasa</p>
                            <p class="text-xs text-slate-500">Zisizochaguliwa zinabaki zikisubiri malipo.</p>
                        </div>
                        <div class="space-y-4">
                        @foreach($invoice->items->groupBy('item_type') as $type => $items)
                            <section>
                                <h4 class="mb-1.5 text-xs font-semibold uppercase tracking-wide text-slate-500">{{ str_replace('_', ' ', $type) }}</h4>
                                <div class="divide-y divide-slate-200 overflow-hidden rounded-md border border-slate-200 dark:divide-slate-700 dark:border-slate-700">
                                @foreach($items as $item)
                                    @php
                                        $outstanding = max(0, (float) $item->patient_amount - (float) $item->paid_amount);
                                        $inactive = in_array($item->status, ['cancelled', 'reversed', 'non_billable'], true);
                                        $selected = in_array((string) $item->id, array_map('strval', $selectedItems), true);
                                        $statusLabel = $inactive ? ucfirst($item->status) : ($outstanding <= 0 ? 'PAID / CLEARED' : ((float) $item->paid_amount > 0 ? 'PARTIALLY PAID' : 'UNPAID'));
                                        $statusClass = $inactive ? 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300' : ($outstanding <= 0 ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-300' : ((float) $item->paid_amount > 0 ? 'bg-amber-50 text-amber-700 dark:bg-amber-950/40 dark:text-amber-300' : 'bg-rose-50 text-rose-700 dark:bg-rose-950/40 dark:text-rose-300'));
                                        $rx = $item->prescriptionItem;
                                        $directions = $rx ? collect([
                                            $rx->dose,
                                            \App\Support\MedicationDirections::displayFrequency($rx->frequency),
                                            match ($rx->duration_unit) {
                                                'until_finished' => 'Until finished',
                                                'single_dose' => 'Single dose',
                                                default => filled($rx->duration_value) ? $rx->duration_value.' '.$rx->duration_unit : null,
                                            },
                                            \App\Support\MedicationDirections::displayRoute($rx->route),
                                        ])->filter()->join(' · ') : null;
                                    @endphp
                                    <div wire:key="payment-item-{{ $item->id }}" @class(['grid gap-3 p-3 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-start', 'bg-primary/5' => $selected])>
                                        <label class="flex min-w-0 items-start gap-3">
                                            <input type="checkbox" wire:model.live="selectedItems" value="{{ $item->id }}" @disabled($inactive || $outstanding <= 0) class="mt-1 h-4 w-4 shrink-0 rounded border-slate-300">
                                            <span class="min-w-0">
                                                <span class="flex flex-wrap items-center gap-2">
                                                    <span class="font-medium [overflow-wrap:anywhere]">{{ $item->description }}</span>
                                                    <span class="rounded px-1.5 py-0.5 text-[11px] font-semibold {{ $statusClass }}">{{ $statusLabel }}</span>
                                                </span>
                                                @if($rx)
                                                    @if($directions)<span class="mt-0.5 block text-xs text-slate-500">{{ $directions }}</span>@endif
                                                    <span class="block text-xs text-slate-500">Idadi: {{ rtrim(rtrim(number_format((float) $rx->quantity, 3, '.', ''), '0'), '.') }} {{ \App\Support\MedicationDirections::quantityUnit($rx->medicine, (float) $rx->quantity) }}@if((float) $rx->dispensed_quantity > 0) · Imetolewa: {{ rtrim(rtrim(number_format((float) $rx->dispensed_quantity, 3, '.', ''), '0'), '.') }}@endif</span>
                                                    @if(filled($rx->instructions))<span class="block text-xs italic text-slate-500 [overflow-wrap:anywhere]">{{ \Illuminate\Support\Str::limit($rx->instructions, 120) }}</span>@endif
                                                @endif
                                            </span>
                                        </label>
                                        <div class="flex flex-wrap items-end gap-x-4 gap-y-2 pl-7 text-sm sm:justify-end sm:pl-0">
                                            <dl class="flex gap-4 text-right">
                                                <div><dt class="text-[11px] text-slate-500">Jumla</dt><dd class="tabular-nums">{{ number_format($item->patient_amount, 2) }}</dd></div>
                                                <div><dt class="text-[11px] text-slate-500">Imelipwa</dt><dd class="tabular-nums">{{ number_format($item->paid_amount, 2) }}</dd></div>
                                                <div><dt class="text-[11px] text-slate-500">Inadaiwa</dt><dd class="font-semibold tabular-nums">{{ number_format($outstanding, 2) }}</dd></div>
                                            </dl>
                                            @if(! $inactive && $outstanding > 0)
                                                <div class="flex items-end gap-2">
                                                    <label class="block text-[11px] text-slate-500">Lipa sasa (TSh)
                                                        <input aria-label="Pay now for {{ $item->description }}" type="number" min="0.01" max="{{ $outstanding }}" step="0.01" wire:model.live.debounce.300ms="itemAmounts.{{ $item->id }}" @disabled(! $selected) class="mt-0.5 block w-28 rounded-md border border-slate-300 px-2 py-1 text-sm tabular-nums disabled:bg-slate-100 dark:border-slate-700 dark:bg-slate-900 dark:disabled:bg-slate-800">
                                                    </label>
                                                    @if($rx)
                                                        <label class="block text-[11px] text-slate-500">au idadi
                                                            <input type="number" min="{{ $rx->medicine?->dispensingUnit?->decimal_allowed ? '0.001' : '1' }}" step="{{ $rx->medicine?->dispensingUnit?->decimal_allowed ? '0.001' : '1' }}" wire:model.live.debounce.300ms="medicineQuantities.{{ $item->id }}" @disabled(! $selected) class="mt-0.5 block w-20 rounded-md border border-slate-300 px-2 py-1 text-sm tabular-nums disabled:bg-slate-100 dark:border-slate-700 dark:bg-slate-900 dark:disabled:bg-slate-800">
                                                        </label>
                                                    @endif
                                                </div>
                                            @endif
                                        </div>
                                    </div>
                                @endforeach
                                </div>
                            </section>
                        @endforeach
                        </div>
                        <p class="mt-3 text-right font-semibold">Jumla uliyochagua: TSh {{ number_format($this->selectedTotal(), 2) }}</p>
                        @error('allocations') <p role="alert" class="text-sm text-red-600">{{ $message }}</p> @enderror
                    </div>

                    <label class="block">
                        <span class="text-sm">Method</span>
                        <select wire:model.live="payment_method_id" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-900">
                            <option value="">Select</option>
                            @foreach($methods as $method)
                                <option value="{{ $method->id }}">{{ $method->name }}</option>
                            @endforeach
                        </select>
                        @error('payment_method_id')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                        @enderror
                    </label>

                    <label class="block">
                        <span class="text-sm">Amount received (must equal selected total)</span>
                        <input type="number" step="0.01" min="0.01" wire:model.live="amount" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-900">
                        @error('amount')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                        @enderror
                    </label>

                    <label class="block">
                        <span class="text-sm">Reference</span>
                        <input type="text" wire:model="transaction_reference" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-900">
                        @error('transaction_reference')
                            <p class="mt-1 text-xs text-red-600">{{ $message }}</p>
                        @enderror
                    </label>

                    <div class="flex justify-end gap-2">
                        <button type="button" wire:click="closePaymentModal" class="rounded-md border border-slate-300 px-4 py-2 text-sm dark:border-slate-700">Cancel</button>
                        <x-primary-button type="submit" wire:loading.attr="disabled" wire:target="confirmPayment">
                            <span wire:loading.remove wire:target="confirmPayment">Confirm Payment</span>
                            <span wire:loading wire:target="confirmPayment">Inahifadhi...</span>
                        </x-primary-button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if($showCashierSessionModal)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/60 p-4" role="dialog" aria-modal="true">
            <div class="w-full max-w-md rounded-md bg-white p-5 shadow-xl dark:bg-card-dark">
                <h3 class="mb-4 font-semibold">Open Cashier Session</h3>
                <form wire:submit="openCashierSession" class="space-y-4">
                    @error('session')
                        <p class="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-900/60 dark:bg-red-950/30 dark:text-red-300">{{ $message }}</p>
                    @enderror
                    <label class="block">
                        <span class="text-sm">Shift</span>
                        <select wire:model="cashierSessionForm.shift" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-900">
                            <option value="morning">Morning</option>
                            <option value="afternoon">Afternoon</option>
                            <option value="evening">Evening</option>
                            <option value="night">Night</option>
                            <option value="custom">Custom</option>
                        </select>
                        @error('cashierSessionForm.shift')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                    </label>
                    <label class="block">
                        <span class="text-sm">Opening Float</span>
                        <input type="number" step="0.01" min="0" wire:model="cashierSessionForm.opening_float" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-900">
                        @error('cashierSessionForm.opening_float')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                    </label>
                    <label class="block">
                        <span class="text-sm">Cash Drawer</span>
                        <input type="text" wire:model="cashierSessionForm.cash_drawer" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-900">
                        @error('cashierSessionForm.cash_drawer')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                    </label>
                    <label class="block">
                        <span class="text-sm">Notes</span>
                        <textarea rows="3" wire:model="cashierSessionForm.notes" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2 dark:border-slate-700 dark:bg-slate-900"></textarea>
                        @error('cashierSessionForm.notes')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                    </label>
                    <div class="flex justify-end gap-2">
                        <button type="button" wire:click="closeCashierSessionModal" class="rounded-md border border-slate-300 px-4 py-2 text-sm dark:border-slate-700">Cancel</button>
                        <x-primary-button type="submit" wire:loading.attr="disabled" wire:target="openCashierSession">
                            <span wire:loading.remove wire:target="openCashierSession">Open Session</span>
                            <span wire:loading wire:target="openCashierSession">Inafungua...</span>
                        </x-primary-button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
