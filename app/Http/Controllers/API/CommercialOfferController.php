<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Tariff;
use App\Http\Requests\CommercialOfferRequest;
use App\Models\Ai\AiTariffPlan;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use App\Http\Middleware\VerifyCommercialOfferCaller;
use App\Support\CommercialOfferFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Spatie\Browsershot\Browsershot;

class CommercialOfferController extends Controller
{
    /**
     * Generate and download commercial offer PDF
     */
    public function generate(CommercialOfferRequest $request): Response
    {
        $data = $request->getOfferData();
        $data['client_name'] = CommercialOfferFile::sanitizeClientName((string) $data['client_name']);

        $pdf = Pdf::loadView('offer', $data)
            ->setPaper('a4', 'portrait')
            ->setOptions([
                'isHtml5ParserEnabled' => true,
                'isRemoteEnabled' => false,
                'defaultFont' => 'dejavu sans',
                'dpi' => 96,
                'isPhpEnabled' => false,
                'isJavascriptEnabled' => false,
            ]);

        $filename = CommercialOfferFile::fileName($data['client_name'], (string) $data['date']);

        // Сохраняем PDF в storage
        $storagePath = 'commercial-offers/' . date('Y/m') . '/' . $filename;
        Storage::disk('public')->put($storagePath, $pdf->output());

        $this->journal($request, 'getCommercialOfferPdf', $data['client_name'], $data['calculations']['grand_total'] ?? null, $data['currency'] ?? null, $storagePath);

        return $pdf->download($filename);
    }

    /**
     * Generate commercial offer PDF with new design
     */
    public function generateOffer(Request $request): Response
    {
        $validated = $request->validate([
            'client_name' => 'required|string|max:255',
            'manager_name' => 'required|string|max:255',
            'date' => 'nullable|date_format:d.m.Y',

            'tariff' => 'required|array',
            'tariff.name' => 'required|string|max:255',
            'tariff.period_months' => 'required|integer|min:1',
            'tariff.monthly_price' => 'required|numeric|min:0',

            // Что входит в тариф (страница 2)
            'tariff_features' => 'nullable|array',
            'tariff_features.*.name' => 'required|string|max:255',
            'tariff_features.*.value' => 'nullable|string|max:255', // если null - галочка

            'additional_users' => 'nullable|array',
            'additional_users.quantity' => 'nullable|integer|min:0',
            'additional_users.price_per_user' => 'nullable|numeric|min:0',

            'modules' => 'required|array',
            'modules.*.name' => 'required|string|max:255',
            'modules.*.status' => 'required|in:included,selected,not_available',
            'modules.*.price' => 'nullable|numeric|min:0',
            'modules.*.is_one_time' => 'nullable|boolean',
            'modules.*.isOneTime' => 'nullable|boolean',
            'modules.*.type' => 'nullable|string|max:50',

            // Единоразовые услуги внедрения (страница 4)
            'one_time_services' => 'nullable|array',
            'one_time_services.*.name' => 'required|string|max:255',
            'one_time_services.*.status' => 'nullable|in:included,selected', // included = галочка, selected = показать цену
            'one_time_services.*.price' => 'nullable|numeric|min:0',
            'one_time_services.*.value' => 'nullable|string|max:255', // текстовое значение (10 канала)

            'implementation' => 'nullable|array',
            'implementation.enabled' => 'nullable|boolean',
            'implementation.base_price' => 'nullable|numeric|min:0',
            'implementation.price' => 'nullable|numeric|min:0',
            'implementation.discount_percent' => 'nullable|numeric|min:0|max:100',
            'implementation.discount_percent_base' => 'nullable|numeric|min:0|max:100',
            'implementation.discount_percent_12_extra' => 'nullable|numeric|min:0|max:100',
            'implementation.discount_amount' => 'nullable|numeric|min:0',
            'implementation.months_12_discount_applied' => 'nullable|boolean',

            'contacts' => 'nullable|array',
            'contacts.phone' => 'nullable|string|max:50',
            'contacts.website' => 'nullable|string|max:100',
            'contacts.telegram' => 'nullable|string|max:100',

            'ai_item' => 'nullable|array',
            'ai_item.plan_id' => 'nullable|integer',
            'ai_item.plan_name' => 'nullable|string|max:255',
            'ai_item.category' => 'nullable|string|max:64',
            'ai_item.period_months' => 'nullable|integer|min:0|max:36',
            'ai_item.demo_days' => 'nullable|integer|min:0|max:31',
            'ai_item.gift_months' => 'nullable|integer|min:0|max:36',
            'ai_item.unit_price' => 'nullable|numeric|min:0',
            'ai_item.discount_percent' => 'nullable|numeric|min:0|max:100',
            'ai_item.original_price' => 'nullable|numeric|min:0',
            'ai_item.total_price' => 'nullable|numeric|min:0',
            'ai_item.current_month_amount' => 'nullable|numeric|min:0',
            'ai_item.balance_topup' => 'nullable|numeric|min:0',

            'ai_items' => 'nullable|array',
            'ai_items.*.plan_id' => 'nullable|integer',
            'ai_items.*.plan_name' => 'nullable|string|max:255',
            'ai_items.*.category' => 'nullable|string|max:64',
            'ai_items.*.period_months' => 'nullable|integer|min:0|max:36',
            'ai_items.*.demo_days' => 'nullable|integer|min:0|max:31',
            'ai_items.*.gift_months' => 'nullable|integer|min:0|max:36',
            'ai_items.*.unit_price' => 'nullable|numeric|min:0',
            'ai_items.*.discount_percent' => 'nullable|numeric|min:0|max:100',
            'ai_items.*.original_price' => 'nullable|numeric|min:0',
            'ai_items.*.total_price' => 'nullable|numeric|min:0',
            'ai_items.*.current_month_amount' => 'nullable|numeric|min:0',
            'ai_items.*.balance_topup' => 'nullable|numeric|min:0',

            'services_only' => 'nullable|boolean',
            'currency' => 'nullable|string|max:20', // сум, $, € и т.д.
            'validity_days' => 'nullable|integer|min:1|max:365',
            'hide_discounts' => 'nullable|boolean', // sham-new-back: без зачёркнутых цен и строк скидок
            'travel_expenses' => 'nullable|numeric|min:0', // > 0 — строка в разовых услугах, иначе текст «не указаны»
        ]);

        $validated['client_name'] = CommercialOfferFile::sanitizeClientName((string) $validated['client_name']);
        $validated['tariff_features'] = Tariff::sanitizeOfferLines($validated['tariff_features'] ?? []);
        $validated['modules'] = Tariff::sanitizeOfferLines($validated['modules'] ?? []);
        // Разовые услуги не фильтруем: менеджер может вписать их вручную через «+» в КП-генераторе
        // (например, «Лицензия … аккаунт телеграм»), и они должны попасть в PDF и в итог.
        $validated['one_time_services'] = array_values($validated['one_time_services'] ?? []);

        $currency = $validated['currency'] ?? 'сум';

        $periodMonths = $validated['tariff']['period_months'];

        $tariffTotal = $validated['tariff']['monthly_price'] * $periodMonths;

        $usersTotal = 0;
        if (isset($validated['additional_users']) && $validated['additional_users']['quantity'] > 0) {
            $usersTotal = $validated['additional_users']['quantity']
                * $validated['additional_users']['price_per_user']
                * $periodMonths;
        }

        // One-time total (сумма услуг со статусом selected)
        $oneTimeTotal = 0;
        $selectedOneTimeServices = [];
        if (isset($validated['one_time_services'])) {
            foreach ($validated['one_time_services'] as $service) {
                if (isset($service['status']) && $service['status'] === 'selected' && isset($service['price'])) {
                    $oneTimeTotal += (float)$service['price'];
                    $selectedOneTimeServices[] = (string)$service['name'];
                }
            }
        }

        // Modules total (only selected monthly modules). One-time services can still
        // be present in modules for display, but they must not be multiplied by period.
        $modulesTotal = 0;
        foreach ($validated['modules'] as $module) {
            if ($module['status'] !== 'selected' || !isset($module['price'])) {
                continue;
            }

            $price = (float)$module['price'];
            if ($this->isOneTimeModule($module, $selectedOneTimeServices)) {
                if (!$this->hasMatchingOneTimeService((string)$module['name'], $selectedOneTimeServices)) {
                    $oneTimeTotal += $price;
                }
                continue;
            }

            $modulesTotal += $price * $periodMonths;
        }

        $aiItems = $this->normalizeAiItemsFromRequest($validated);
        $aiTotal = round(array_sum(array_column($aiItems, 'charge_total')), 4);
        $aiItem = $aiItems[0] ?? null;

        // Grand total
        $grandTotal = $tariffTotal + $usersTotal + $modulesTotal + $oneTimeTotal + $aiTotal;

        // Validity date
        $validityDays = $validated['validity_days'] ?? 30;
        $validityDate = now()->addDays($validityDays)->format('d.m.Y');

        // Prepare view data
        $viewData = [
            'isPdf' => true,
            'servicesOnly' => (bool) ($validated['services_only'] ?? false),
            'hideDiscounts' => (bool) ($validated['hide_discounts'] ?? false),
            'travelExpenses' => (float) ($validated['travel_expenses'] ?? 0),
            'client' => $validated['client_name'],
            'manager' => $validated['manager_name'],
            'date' => $validated['date'] ?? now()->format('d.m.Y'),
            'tariff' => $validated['tariff'],
            'tariff_features' => $validated['tariff_features'] ?? [],
            'additional_users' => $validated['additional_users'] ?? ['quantity' => 0, 'price_per_user' => 0],
            'modules' => $validated['modules'],
            'one_time_services' => $validated['one_time_services'] ?? [],
            'implementation' => $validated['implementation'] ?? [],
            'ai_item' => $aiItem,
            'ai_items' => $aiItems,
            'contacts' => $validated['contacts'],
            'currency' => $currency,
            'validity_date' => $validityDate,
            'calculations' => [
                'tariff_total' => $tariffTotal,
                'users_total' => $usersTotal,
                'modules_total' => $modulesTotal,
                'one_time_total' => $oneTimeTotal,
                'ai_total' => $aiTotal,
                'grand_total' => $grandTotal,
            ],
        ];

        $html = view('commercial-offer', $viewData)->render();

        $pdf = Browsershot::html($html)
            ->setNodeBinary('/usr/bin/node')
            ->setNpmBinary('/usr/bin/npm')
            ->setChromePath('/usr/bin/google-chrome-stable')
            ->noSandbox()
            ->format('A4')
            ->showBackground()
            ->setOption('args', ['--no-sandbox', '--print-to-pdf-no-header'])
            ->emulateMedia('screen')
            ->pdf();

        $filename = CommercialOfferFile::fileName($validated['client_name'], (string) $viewData['date']);

        // Сохраняем PDF в storage
        $storagePath = 'commercial-offers/' . date('Y/m') . '/' . $filename;
        Storage::disk('public')->put($storagePath, $pdf);

        $this->journal($request, 'generateOffer', $validated['client_name'], $grandTotal, $currency, $storagePath);

        return response($pdf)
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'attachment; filename="' . $filename . '"');
    }

    /**
     * Журнал генерации КП: кто (actor из VerifyCommercialOfferCaller), для кого, сумма.
     */
    private function journal(Request $request, string $endpoint, string $clientName, mixed $total, ?string $currency, string $storagePath): void
    {
        try {
            Log::channel('commercial_offers')->info('commercial offer generated', [
                'endpoint' => $endpoint,
                'actor' => (string) $request->attributes->get(VerifyCommercialOfferCaller::ACTOR_ATTRIBUTE, ''),
                'actor_name' => (string) $request->attributes->get(VerifyCommercialOfferCaller::ACTOR_NAME_ATTRIBUTE, ''),
                'client_name' => $clientName,
                'grand_total' => is_numeric($total) ? round((float) $total, 2) : null,
                'currency' => $currency,
                'file' => $storagePath,
            ]);
        } catch (\Throwable $e) {
            // Журнал не должен ломать выдачу PDF.
            Log::warning('commercial offer journal failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Preview commercial offer in browser
     */
    public function preview(CommercialOfferRequest $request): Response
    {
        $data = $request->getOfferData();

        $pdf = Pdf::loadView('pdf.commercial-offer', $data)
            ->setPaper('a4', 'portrait')
            ->setOptions([
                'isHtml5ParserEnabled' => true,
                'isRemoteEnabled' => true,
                'defaultFont' => 'dejavu sans',
                'dpi' => 150,
            ]);

        return $pdf->stream('preview.pdf');
    }

    /**
     * Generate PDF for simple commercial-offer page (query params: client, manager, date)
     */
    public function simple(Request $request): Response
    {
        $viewData = $this->getTestData();

        $html = view('commercial-offer', $viewData)->render();

        $pdf = Browsershot::html($html)
            ->setNodeBinary('/usr/bin/node')
            ->setNpmBinary('/usr/bin/npm')
            ->setChromePath('/usr/bin/google-chrome')
            ->noSandbox()
            ->format('A4')
            ->showBackground()
            ->setOption('args', ['--no-sandbox', '--print-to-pdf-no-header'])
            ->emulateMedia('screen')
            ->pdf();

        return response($pdf)
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'inline; filename="offer.pdf"');
    }

    /**
     * Preview page for PDF generation
     */
    public function previewPage()
    {
        return view('commercial-offer', $this->getTestData());
    }

    /**
     * @return list<array{
     *     category: string,
     *     label: string,
     *     plan_name: string,
     *     period_months: int,
     *     demo_days: int,
     *     gift_months: int,
     *     unit_price: float,
     *     discount_percent: float,
     *     original_price: float,
     *     total_price: float,
     *     current_month_amount: float,
     *     balance_topup: float,
     *     charge_total: float
     * }>
     */
    private function normalizeAiItemsFromRequest(array $validated): array
    {
        $rows = $validated['ai_items'] ?? [];
        if (! is_array($rows) || $rows === []) {
            $single = $validated['ai_item'] ?? null;
            $rows = is_array($single) && ($single['plan_name'] ?? $single['plan_id'] ?? null)
                ? [$single]
                : [];
        }

        $order = [
            AiTariffPlan::CATEGORY_CHAT => 0,
            AiTariffPlan::CATEGORY_CALL_ANALYSE => 1,
        ];
        $labels = AiTariffPlan::categoryLabels();
        $normalized = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $category = AiTariffPlan::normalizeCategory((string) ($row['category'] ?? 'chat'));
            $isCallAnalyse = $category === AiTariffPlan::CATEGORY_CALL_ANALYSE;
            $current = max(0, (float) ($row['current_month_amount'] ?? 0));
            $total = max(0, (float) ($row['total_price'] ?? 0));
            $topup = $isCallAnalyse ? 0.0 : max(0, (float) ($row['balance_topup'] ?? 0));
            $gift = $isCallAnalyse ? 0 : max(0, (int) ($row['gift_months'] ?? 0));
            $discount = $isCallAnalyse ? 0.0 : max(0, (float) ($row['discount_percent'] ?? 0));
            $charge = round($current + $total + $topup, 4);

            if ($charge <= 0 && $gift <= 0 && empty($row['plan_name'])) {
                continue;
            }

            $normalized[] = [
                'category' => $category,
                'label' => $labels[$category] ?? 'ИИ-Агент',
                'plan_name' => (string) ($row['plan_name'] ?? ''),
                'period_months' => max(0, (int) ($row['period_months'] ?? 0)),
                'demo_days' => max(0, (int) ($row['demo_days'] ?? 0)),
                'gift_months' => $gift,
                'unit_price' => max(0, (float) ($row['unit_price'] ?? 0)),
                'discount_percent' => $discount,
                'original_price' => max(0, (float) ($row['original_price'] ?? 0)),
                'total_price' => $total,
                'current_month_amount' => $current,
                'balance_topup' => $topup,
                'charge_total' => $charge,
            ];
        }

        usort($normalized, static function (array $a, array $b) use ($order): int {
            return ($order[$a['category']] ?? 99) <=> ($order[$b['category']] ?? 99);
        });

        return $normalized;
    }

    private function isOneTimeModule(array $module, array $selectedOneTimeServices): bool
    {
        if ((bool)($module['is_one_time'] ?? false)) {
            return true;
        }

        if ((bool)($module['isOneTime'] ?? false)) {
            return true;
        }

        if (($module['type'] ?? null) === 'one_time') {
            return true;
        }

        return $this->hasMatchingOneTimeService((string)($module['name'] ?? ''), $selectedOneTimeServices);
    }

    private function hasMatchingOneTimeService(string $moduleName, array $selectedOneTimeServices): bool
    {
        $moduleName = $this->normalizeOfferLineName($moduleName);
        if ($moduleName === '') {
            return false;
        }

        foreach ($selectedOneTimeServices as $serviceName) {
            $serviceName = $this->normalizeOfferLineName((string)$serviceName);
            if ($serviceName === '') {
                continue;
            }

            if ($serviceName === $moduleName || str_contains($serviceName, $moduleName)) {
                return true;
            }
        }

        return false;
    }

    private function normalizeOfferLineName(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = str_replace('ё', 'е', $value);
        $value = preg_replace('/^(подключение|внедрение)\s*:\s*/u', '', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim($value);
    }

    /**
     * Get test data for preview/simple methods
     */
    private function getTestData(): array
    {
        $periodMonths = 6;
        $tariffMonthly = 1700000;
        $usersQty = 30;
        $userPrice = 25800;

        // Что входит в тариф (страница 2)
        $tariffFeatures = [
            ['name' => 'Количество пользователей', 'value' => '30 шт.'],
            ['name' => 'Дашборд'],
            ['name' => 'Интеграция Instagram', 'value' => '10 канал'],
            ['name' => 'Интеграция WhatsApp', 'value' => '10 канал'],
            ['name' => 'Интеграция Messenger', 'value' => '10 канал'],
            ['name' => 'Мобильное приложение'],
            ['name' => 'Контроль доступ'],
            ['name' => 'Управление задачами'],
            ['name' => 'Календарь'],
            ['name' => 'SMS - рассылка'],
        ];

        // Дополнительные модули (страница 3)
        $modules = [
            ['name' => 'Mini-app B2B (партнёры, дилеры)', 'status' => 'included', 'price' => 0],
            ['name' => 'Mini-app B2C (клиенты, заявки)', 'status' => 'included', 'price' => 0],
            ['name' => 'IP-Телефония (Сипуну)', 'status' => 'included', 'price' => 0],
            ['name' => 'Подключение IP-телефонии', 'status' => 'included', 'price' => 0],
            ['name' => 'Интернет-магазин', 'status' => 'selected', 'price' => 399000],
            ['name' => 'Подключение интернет-магазина', 'status' => 'not_available', 'price' => 0],
            ['name' => 'Дополнительные каналы соцсети', 'status' => 'selected', 'price' => 129000],
            ['name' => 'Дополнительная воронка', 'status' => 'selected', 'price' => 129000],
            ['name' => 'SMS - Рассылка', 'status' => 'included', 'price' => 0],
            ['name' => 'Складской учет и касса', 'status' => 'not_available', 'price' => 129000],
            ['name' => 'Интеграция с 1С', 'status' => 'not_available', 'price' => 0],
        ];

        // Единоразовые услуги внедрения (страница 4)
        $oneTimeServices = [
            ['name' => 'Анализ бизнес-процессов', 'status' => 'included', 'price' => 0],
            ['name' => 'Настройка воронок продаж', 'status' => 'included', 'price' => 0],
            ['name' => 'Настройка доступа пользователей', 'status' => 'included', 'price' => 0],
            ['name' => 'Обучение сотрудников', 'status' => 'included', 'price' => 0],
            ['name' => 'Консультационная поддержка', 'status' => 'included', 'price' => 0],
            ['name' => 'Интеграция Instagram', 'status' => 'included', 'value' => '10 канала'],
            ['name' => 'Интеграция WhatsApp', 'status' => 'included', 'value' => '10 канала'],
            ['name' => 'Интеграция Messenger', 'status' => 'included', 'value' => '10 канала'],
            ['name' => 'Внедрение', 'status' => 'selected', 'price' => 30600000],
        ];

        // Calculate totals
        $tariffTotal = $tariffMonthly * $periodMonths;
        $usersTotal = 0; // в тарифе уже 30 пользователей

        $modulesTotal = 0;
        foreach ($modules as $module) {
            if ($module['status'] === 'selected') {
                $modulesTotal += $module['price'] * $periodMonths;
            }
        }

        // Подсчет единоразовых услуг
        $oneTimeTotal = 0;
        foreach ($oneTimeServices as $service) {
            if (isset($service['status']) && $service['status'] === 'selected' && isset($service['price'])) {
                $oneTimeTotal += $service['price'];
            }
        }
        // Если все included - ставим фиксированную сумму для демо
        if ($oneTimeTotal === 0) {
            $oneTimeTotal = 36000000;
        }

        return [
            'isPdf' => true,
            'client' => 'ООО Рога и копыта',
            'manager' => 'Иван Иванов',
            'date' => now()->format('d.m.Y'),
            'tariff' => [
                'name' => 'VIP',
                'period_months' => $periodMonths,
                'monthly_price' => $tariffMonthly,
            ],
            'tariff_features' => $tariffFeatures,
            'additional_users' => [
                'quantity' => 0,
                'price_per_user' => $userPrice,
            ],
            'modules' => $modules,
            'one_time_services' => $oneTimeServices,
            'implementation' => [
                'enabled' => true,
                'base_price' => 36000000,
                'price' => 30600000,
                'discount_percent' => 15,
                'discount_percent_base' => 0,
                'discount_percent_12_extra' => 15,
                'discount_amount' => 5400000,
                'months_12_discount_applied' => true,
            ],
            'contacts' => [
                'phone' => '+998 78 555 7416',
                'website' => 'shamcrm.com',
                'telegram' => '@shamcrm_uz',
            ],
            'currency' => 'сум',
            'validity_date' => now()->addDays(30)->format('d.m.Y'),
            'calculations' => [
                'tariff_total' => $tariffTotal,
                'users_total' => $usersTotal,
                'modules_total' => $modulesTotal,
                'one_time_total' => $oneTimeTotal,
                'grand_total' => $tariffTotal + $usersTotal + $modulesTotal + $oneTimeTotal,
            ],
        ];
    }
}
