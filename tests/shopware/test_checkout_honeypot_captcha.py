from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]
PERF_SRC = ROOT / "shopware/custom/plugins/HollywoolPerf/src"
SUBSCRIBER = PERF_SRC / "Storefront/Subscriber/CheckoutHoneypotCaptchaSubscriber.php"
TEMPLATE = PERF_SRC / "Resources/views/storefront/component/account/register.html.twig"
FOOTER_TEMPLATE = PERF_SRC / "Resources/views/storefront/layout/footer/footer.html.twig"
SERVICES_XML = PERF_SRC / "Resources/config/services.xml"


def test_checkout_uses_server_validated_honeypot_without_visible_captcha() -> None:
    subscriber = SUBSCRIBER.read_text()
    template = TEMPLATE.read_text()
    services = SERVICES_XML.read_text()

    assert "frontend.account.register.save" in subscriber
    assert "frontend.checkout.register.page" in subscriber
    assert "HoneypotCaptcha" in subscriber
    assert "isValid" in subscriber
    assert "ATTRIBUTE_CAPTCHA, false" in subscriber
    assert "captcha/honeypot.html.twig" in template
    assert "frontend.checkout.register.page" in template
    assert "parent()" in template
    assert "component/captcha/base.html.twig" not in template
    assert "CheckoutHoneypotCaptchaSubscriber" in services


def test_footer_newsletter_uses_server_validated_honeypot_without_visible_captcha() -> None:
    subscriber = SUBSCRIBER.read_text()
    template = FOOTER_TEMPLATE.read_text()

    assert "frontend.form.newsletter.register.handle" in subscriber
    assert "hwFooterNewsletter" in subscriber
    assert 'name="hwFooterNewsletter"' in template
    assert "captcha/honeypot.html.twig" in template
    assert "component/captcha/base.html.twig" not in template
