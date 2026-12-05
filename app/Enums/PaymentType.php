<?php

namespace App\Enums;

enum PaymentType: string
{
    case CLICK = 'click';
    case PAYME = 'payme';
    // Бонус за приглашённого друга (без реальной оплаты), см. ReferralService.
    case REFERRAL = 'referral';
}
