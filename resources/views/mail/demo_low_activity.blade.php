<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <title>3 шага, чтобы начать работу в shamCRM</title>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <style>
        body{font-family:Arial,sans-serif;line-height:1.6;background:#f4f4f4;margin:0;padding:20px;color:#333}
        .container{max-width:600px;background:#fff;margin:auto;padding:24px;border-radius:10px}
        .header{font-size:20px;font-weight:bold;text-align:center;margin-bottom:16px}
        .note{background:#f5f6ff;border-radius:8px;padding:14px 16px;margin:18px 0}
        .btn{display:inline-block;padding:12px 18px;border-radius:6px;background:#2b3180;color:#fff !important;font-weight:bold;text-decoration:none}
        .footer{margin-top:20px;font-size:14px;text-align:center;color:#666}
        a{color:#2a7ae2;text-decoration:none}
    </style>
</head>
<body>
<div class="container">
    <div class="header">shamCRM</div>
    <p>Здравствуйте{{ $clientName ? ', ' . $clientName : '' }}!</p>
    <p>Ваш демо-доступ ещё действует. Чтобы увидеть, как shamCRM помогает в продажах, достаточно трёх шагов:</p>
    <ol>
        <li>Добавьте первого клиента или лид.</li>
        <li>Создайте сделку и переместите её по этапам.</li>
        <li>Подключите мессенджер, чтобы переписка шла в CRM.</li>
    </ol>
    @if($crmUrl)
        <p style="text-align:center;margin:18px 0;">
            <a class="btn" href="{{ $crmUrl }}">Открыть shamCRM</a>
        </p>
    @endif
    <div class="note">
        Если нужна помощь с настройкой, напишите нам в Telegram:
        <a href="{{ $telegramUrl }}">{{ $telegram }}</a>.
    </div>
    <div class="footer">
        <a href="https://shamcrm.com">shamcrm.com</a><br>
        +998-55-588-81-00
    </div>
</div>
</body>
</html>
