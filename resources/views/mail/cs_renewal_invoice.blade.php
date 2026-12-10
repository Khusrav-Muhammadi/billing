<p>Здравствуйте{{ trim((string) ($recipientName ?? '')) !== '' ? ', ' . $recipientName : '' }}.</p>

<p>Выставлен счёт на продление shamCRM № {{ $number }}.</p>

<p>
    Сумма: {{ $amount }} {{ $currency }}<br>
    Период: {{ $periodFrom }} — {{ $periodTo }}
</p>

@if(!empty($paymentUrl))
    <p><a href="{{ $paymentUrl }}">Оплатить онлайн</a></p>
@endif

<p>Счёт в PDF приложен к письму.</p>

<p>Спасибо.</p>
