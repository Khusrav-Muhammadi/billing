@extends('layouts.admin')

@section('title')
    Скидки клиентам
@endsection

@section('content')
    @php
        $money = static fn ($value): string => number_format((float) $value, 2, ',', ' ');
        $percent = static fn ($value): string => rtrim(rtrim(number_format((float) $value, 2, ',', ' '), '0'), ',') . '%';
        $statuses = [
            'active' => ['Действует', 'badge-success'],
            'reserved' => ['Ждёт оплаты', 'badge-warning'],
            'scheduled' => ['Ещё не началась', 'badge-secondary'],
            'used' => ['Использована', 'badge-secondary'],
            'expired' => ['Истекла', 'badge-secondary'],
            'canceled' => ['Отменена', 'badge-danger'],
        ];
    @endphp

    <div class="card-body">
        <div class="d-flex flex-wrap align-items-end gap-2 mb-3">
            <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#createDiscount">
                Добавить скидку
            </button>
            <form method="GET" action="{{ route('client-discounts.index') }}" class="d-flex gap-2">
                <input type="text" name="search" class="form-control" style="width: 280px;" value="{{ $search }}"
                       placeholder="Клиент, ID, телефон или поддомен">
                <button type="submit" class="btn btn-outline-primary">Найти</button>
                @if($search !== '')
                    <a href="{{ route('client-discounts.index') }}" class="btn btn-secondary">Сбросить</a>
                @endif
            </form>
        </div>

        <div class="table-responsive">
            <table class="table table-hover">
                <thead>
                <tr>
                    <th>№</th>
                    <th>Клиент</th>
                    <th>Скидка</th>
                    <th>Использовано</th>
                    <th>Остаток</th>
                    <th>Срок</th>
                    <th>Статус</th>
                    <th>Комментарий</th>
                    <th>Автор</th>
                    <th>Дата</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                @forelse($discounts as $discount)
                    @php
                        $code = $discount->statusCode();
                        $currency = strtoupper((string) $discount->currency?->symbol_code);
                        $hasRemainder = $discount->canceled_at === null && $discount->hasRemainder($discount->usages);
                    @endphp
                    <tr>
                        <td>{{ $discount->id }}</td>
                        <td>
                            {{ $discount->organization?->name ?? '—' }}
                            <div class="text-muted small">
                                {{ collect([$discount->organization?->order_number, $discount->organization?->client?->sub_domain])->filter()->implode(' · ') }}
                            </div>
                        </td>
                        <td>
                            @if($discount->isPercent())
                                {{ $percent($discount->percent) }}
                                <div class="text-muted small">{{ $discount->is_reusable ? 'на все оплаты' : 'на одну оплату' }}</div>
                            @else
                                {{ $money($discount->amount) }} {{ $currency }}
                                <div class="text-muted small">виртуальные деньги</div>
                            @endif
                        </td>
                        <td>
                            @forelse($discount->usages->filter->isActive() as $usage)
                                <div>
                                    {{ $money($usage->amount) }}{{ $discount->isPercent() ? '' : ' ' . $currency }}
                                    @if($usage->offer)
                                        <a href="{{ route(\App\Http\Controllers\ApplicationController::getRouteNameForOfferType((string) $usage->offer->request_type), $usage->offer) }}">КП №{{ $usage->commercial_offer_id }}</a>
                                    @else
                                        КП №{{ $usage->commercial_offer_id }}
                                    @endif
                                    @if($usage->status === \App\Models\ClientDiscountUsage::RESERVED)
                                        <span class="text-muted small">ждёт оплаты</span>
                                    @endif
                                </div>
                            @empty
                                —
                            @endforelse
                        </td>
                        <td>
                            @if($discount->canceled_at || !$hasRemainder)
                                —
                            @elseif($discount->isPercent())
                                {{ $discount->is_reusable ? 'без ограничений' : 'одна оплата' }}
                            @else
                                {{ $money($discount->remainingAmount($discount->usages)) }} {{ $currency }}
                            @endif
                        </td>
                        <td>{{ $discount->expires_on ? 'до ' . $discount->expires_on->format('d.m.Y') : 'без срока' }}</td>
                        <td>
                            <span class="badge {{ $statuses[$code][1] }}">{{ $statuses[$code][0] }}</span>
                            @if($discount->canceled_at)
                                <div class="text-muted small">{{ $discount->canceled_at->format('d.m.Y') }}, {{ $discount->canceledBy?->name ?? '—' }}</div>
                            @endif
                        </td>
                        <td style="max-width: 260px; white-space: normal;">{{ $discount->comment ?: '—' }}</td>
                        <td>{{ $discount->author?->name ?? '—' }}</td>
                        <td>{{ $discount->starts_on->format('d.m.Y') }}</td>
                        <td>
                            @if($hasRemainder)
                                <form method="POST" action="{{ route('client-discounts.cancel', $discount) }}"
                                      onsubmit="return confirm('Отменить остаток скидки №{{ $discount->id }}? Уже созданные оплаты со скидкой останутся.');">
                                    @csrf
                                    @method('PATCH')
                                    <button type="submit" class="btn btn-link text-danger p-0">Отменить</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="11" class="text-center">{{ $search !== '' ? 'Скидок у такого клиента нет' : 'Скидок пока нет' }}</td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>

        {{ $discounts->links() }}
    </div>

    <div class="modal fade" id="createDiscount" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <form action="{{ route('client-discounts.store') }}" method="POST" id="discountForm">
                @csrf
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">Скидка клиенту</h5>
                    </div>
                    <div class="modal-body">
                        <div class="form-group mb-2">
                            <label for="discountClient">Клиент</label>
                            <input type="hidden" name="organization_id" id="discountOrganizationId" value="{{ old('organization_id') }}">
                            <input type="text" class="form-control" id="discountClient" name="organization_label" value="{{ old('organization_label') }}"
                                   autocomplete="off" placeholder="Название, ID, телефон или поддомен" required>
                            <div id="discountClientList" style="max-height: 220px; overflow-y: auto; border: 1px solid #e5e7eb; border-radius: 8px; margin-top: 4px;" hidden></div>
                        </div>

                        <div class="form-group mb-2">
                            <label for="discountType">Вид скидки</label>
                            <select name="type" id="discountType" class="form-control">
                                <option value="amount" @selected(old('type', 'amount') === 'amount')>Виртуальные деньги</option>
                                <option value="percent" @selected(old('type') === 'percent')>Процент</option>
                            </select>
                        </div>

                        <div class="form-group mb-2" data-type="amount">
                            <label for="discountAmount">Сумма, <span id="discountCurrency">{{ old('currency_label') ?: 'валюта клиента' }}</span></label>
                            <input type="hidden" name="currency_label" id="discountCurrencyLabel" value="{{ old('currency_label') }}">
                            <input type="number" class="form-control" id="discountAmount" name="amount" value="{{ old('amount') }}" min="0.01" step="0.01">
                            <small class="text-muted">Тратится до нуля. Остаток перейдёт на следующую оплату.</small>
                        </div>

                        <div class="form-group mb-2" data-type="percent">
                            <label for="discountPercent">Процент</label>
                            <input type="number" class="form-control" id="discountPercent" name="percent" value="{{ old('percent') }}" min="0.01" max="100" step="0.01">
                        </div>
                        <div class="form-group mb-2" data-type="percent">
                            <label for="discountReusable">Действует</label>
                            <select name="is_reusable" id="discountReusable" class="form-control">
                                <option value="0" @selected(old('is_reusable', '0') === '0')>На одну оплату</option>
                                <option value="1" @selected(old('is_reusable') === '1')>На все оплаты, пока не истечёт срок</option>
                            </select>
                        </div>

                        <div class="form-group mb-2">
                            <label for="discountStartsOn">Дата</label>
                            <input type="date" class="form-control" id="discountStartsOn" name="starts_on" value="{{ old('starts_on', now()->toDateString()) }}" required>
                        </div>
                        <div class="form-group mb-2">
                            <label for="discountExpiresOn">Действует до (необязательно)</label>
                            <input type="date" class="form-control" id="discountExpiresOn" name="expires_on" value="{{ old('expires_on') }}">
                        </div>
                        <div class="form-group mb-2">
                            <label for="discountComment">Комментарий</label>
                            <textarea class="form-control" id="discountComment" name="comment" rows="2" maxlength="1000">{{ old('comment') }}</textarea>
                        </div>
                        <small class="text-muted">После создания изменить скидку нельзя, можно только отменить остаток.</small>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Отмена</button>
                        <button type="submit" class="btn btn-primary">Создать</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
@endsection

@section('script')
    <script>
        (function () {
            const byId = (id) => document.getElementById(id);
            const form = byId('discountForm');
            const client = byId('discountClient');
            const clientId = byId('discountOrganizationId');
            const list = byId('discountClientList');
            const type = byId('discountType');
            let timer = null;
            let lastQuery = '';

            const syncType = () => {
                form.querySelectorAll('[data-type]').forEach((block) => {
                    const active = block.dataset.type === type.value;
                    block.hidden = !active;
                    block.querySelectorAll('input[type=number]').forEach((input) => { input.required = active; input.disabled = !active; });
                });
            };

            const setCurrency = (code) => {
                byId('discountCurrency').textContent = code || 'валюта клиента';
                byId('discountCurrencyLabel').value = code || '';
            };

            const choose = (row) => {
                clientId.value = row.id;
                client.value = row.name;
                client.setCustomValidity('');
                setCurrency(row.currency);
                list.hidden = true;
            };

            const show = (rows) => {
                list.replaceChildren(...rows.map((row) => {
                    const item = document.createElement('button');
                    item.type = 'button';
                    item.style.cssText = 'display:block;width:100%;text-align:left;padding:8px 12px;border:0;background:transparent;';
                    item.textContent = [row.name, row.order_number, row.sub_domain, row.currency].filter(Boolean).join(' · ');
                    item.addEventListener('click', () => choose(row));
                    return item;
                }));
                if (!rows.length) {
                    list.textContent = 'Клиент не найден';
                }
                list.hidden = false;
            };

            client.addEventListener('input', () => {
                clientId.value = '';
                setCurrency('');
                clearTimeout(timer);
                const query = client.value.trim();
                lastQuery = query;
                if (query.length < 2) {
                    list.hidden = true;
                    return;
                }
                timer = setTimeout(async () => {
                    const response = await fetch(`{{ route('client-discounts.organizations') }}?search=${encodeURIComponent(query)}`, { headers: { Accept: 'application/json' } }).catch(() => null);
                    if (query !== lastQuery) return;
                    if (!response || !response.ok) {
                        list.textContent = 'Не удалось загрузить список. Обновите страницу.';
                        list.hidden = false;
                        return;
                    }
                    show((await response.json()).data || []);
                }, 250);
            });

            form.addEventListener('submit', (event) => {
                if (clientId.value) return;
                event.preventDefault();
                client.setCustomValidity('Выберите клиента из списка');
                client.reportValidity();
            });
            client.addEventListener('input', () => client.setCustomValidity(''));
            type.addEventListener('change', syncType);
            syncType();

            @if($errors->any() && old('type'))
                window.addEventListener('load', () => bootstrap.Modal.getOrCreateInstance(byId('createDiscount')).show());
            @endif
        })();
    </script>
@endsection
