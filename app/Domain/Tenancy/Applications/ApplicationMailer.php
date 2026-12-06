<?php

declare(strict_types=1);

namespace App\Domain\Tenancy\Applications;

use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;

/** The three emails an applicant gets. Plain text, Bangla. */
final class ApplicationMailer
{
    public function verify(TenantApplication $app, string $token): void
    {
        $url = $this->base().'/register/verify/'.$token;
        $this->send($app, 'ইমেইল নিশ্চিত করুন', "প্রিয় {$app->owner_name},\n\n\"{$app->isp_name}\" এর রেজিস্ট্রেশন আবেদন পেয়েছি। ইমেইল নিশ্চিত করতে নিচের লিংকে যান (৩ দিন বৈধ):\n{$url}\n\nনিশ্চিত করার পর আমাদের টিম আপনার আবেদন যাচাই করবে এবং অনুমোদন হলে ইমেইলে জানানো হবে।");
    }

    public function approved(TenantApplication $app, string $loginUrl, ?string $trialUntil): void
    {
        $trial = $trialUntil === null ? '' : "\nট্রায়াল চলবে {$trialUntil} পর্যন্ত।";
        $this->send($app, 'আপনার ISP চালু হয়েছে', "প্রিয় {$app->owner_name},\n\nঅভিনন্দন! \"{$app->isp_name}\" অনুমোদিত হয়েছে এবং চালু হয়েছে।\nলগইন: {$loginUrl}\nইমেইল: {$app->owner_email}\nপাসওয়ার্ড: রেজিস্ট্রেশনের সময় যেটা দিয়েছেন।{$trial}");
    }

    public function rejected(TenantApplication $app): void
    {
        $why = $app->reject_reason === null || $app->reject_reason === '' ? '' : "\nকারণ: {$app->reject_reason}";
        $this->send($app, 'আবেদন অনুমোদন করা যায়নি', "প্রিয় {$app->owner_name},\n\nদুঃখিত, \"{$app->isp_name}\" এর আবেদন এখন অনুমোদন করা যায়নি।{$why}\nপ্রয়োজনে আমাদের সাথে যোগাযোগ করুন।");
    }

    private function send(TenantApplication $app, string $subject, string $body): void
    {
        Mail::raw($body, fn (Message $m) => $m->to($app->owner_email)->subject($subject));
    }

    private function base(): string
    {
        return rtrim((string) config('app.url'), '/');
    }
}
