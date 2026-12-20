<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Captcha;

use Shopware\Storefront\Framework\Captcha\AbstractCaptcha;
use Symfony\Component\HttpFoundation\Request;

/**
 * Proof that a browser ran JavaScript, not proof of a human.
 *
 * Why this exists next to the honeypot rather than instead of it.
 * The honeypot asks "did you fill in a field customers cannot see". The bot
 * farming our contact form does read the page first — measured 2026-08-14 in
 * the nginx log: it fetches the form page, then posts one second later, with
 * the honeypot left empty exactly as a customer leaves it. So the honeypot
 * cannot catch it by construction, and no configuration change fixes that.
 *
 * What the same measurement did separate perfectly: the bot never requested a
 * single stylesheet, image or script — 0 of its requests — while every real
 * sender pulled hundreds. It parses HTML and does not run JavaScript. So the
 * cheapest honest question is "did anything on this page execute", and that is
 * all this class asks.
 *
 * It is deliberately NOT cryptography, and the transform is not a secret worth
 * protecting: a bot that decides to run a browser passes this, and that is the
 * accepted ceiling. The point is price — running a headless browser per message
 * costs the sender orders of magnitude more than posting a form.
 *
 * The freshness window is 30 days, not minutes, and that is not sloppiness.
 * The page carrying the token is HTTP-cached, so every visitor can share one
 * token for as long as the cache lives. A short window would expire inside a
 * cached page and quietly break the form for real customers — the failure we
 * would never see, because a customer who cannot write does not write to say so.
 */
class JsProofCaptcha extends AbstractCaptcha
{
    final public const CAPTCHA_NAME = 'hwJsProof';

    final public const NONCE_PARAMETER = 'hw_js_nonce';
    final public const PROOF_PARAMETER = 'hw_js_proof';

    private const MAX_AGE_SECONDS = 2592000;   // 30 days — longer than any page cache
    private const CLOCK_SKEW_SECONDS = 3600;

    public function isValid(Request $request, array $captchaConfig): bool
    {
        $nonce = trim($request->request->getString(self::NONCE_PARAMETER));
        $proof = trim($request->request->getString(self::PROOF_PARAMETER));

        if ($nonce === '' || $proof === '') {
            return false;
        }

        if (!hash_equals(self::answer($nonce), $proof)) {
            return false;
        }

        return $this->issuedRecently($nonce);
    }

    public function getName(): string
    {
        return self::CAPTCHA_NAME;
    }

    /**
     * The transform the page's own script performs. Kept here so the template
     * and the check can never drift apart in different releases.
     */
    public static function answer(string $nonce): string
    {
        return strrev($nonce);
    }

    /**
     * A nonce is "<unix timestamp>-<random>". Anything else is not ours.
     */
    private function issuedRecently(string $nonce): bool
    {
        $issuedAt = strstr($nonce, '-', true);

        if ($issuedAt === false || $issuedAt === '' || !ctype_digit($issuedAt)) {
            return false;
        }

        $age = time() - (int) $issuedAt;

        return $age <= self::MAX_AGE_SECONDS && $age >= -self::CLOCK_SKEW_SECONDS;
    }
}
