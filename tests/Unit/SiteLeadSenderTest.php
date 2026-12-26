<?php

namespace Tests\Unit;

use App\Services\Site\SiteLeadSender;
use Tests\TestCase;

/** Лид партнёра нельзя слать на адрес сайта: берём из карточки только адрес CRM. */
class SiteLeadSenderTest extends TestCase
{
    public function test_referral_link_is_not_a_crm_address(): void
    {
        $this->assertNull(SiteLeadSender::crmFromLink('https://shamcrm.com?partner_id=57'));
        $this->assertNull(SiteLeadSender::crmFromLink('https://shamcrm.com/?partner_id=57'));
        $this->assertNull(SiteLeadSender::crmFromLink('https://shamcrm.com.evil.com/x-back.shamcrm.com'));
        $this->assertNull(SiteLeadSender::crmFromLink(''));
        $this->assertNull(SiteLeadSender::crmFromLink(null));
    }

    public function test_crm_address_is_normalized(): void
    {
        foreach (['https://demo-new-back.shamcrm.com', 'http://demo-new-back.shamcrm.com/', ' https://Demo-new-back.shamcrm.com/login '] as $link) {
            $this->assertSame('https://demo-new-back.shamcrm.com', SiteLeadSender::crmFromLink($link));
        }
    }

    public function test_sales_crm_depends_on_country(): void
    {
        $this->assertSame('https://sham-new-back.shamcrm.com', SiteLeadSender::salesCrm('Узбекистан'));
        $this->assertSame('https://fingroupcrm-new-back.shamcrm.com', SiteLeadSender::salesCrm('Таджикистан'));
        $this->assertSame('https://fingroupcrm-new-back.shamcrm.com', SiteLeadSender::salesCrm(null));
    }
}
