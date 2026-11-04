/**
 * MetropolCard checkout akışı:
 * kart no → "Kod Gönder" (AJAX) → cüzdan (birden çoksa) + OTP alanı açılır →
 * müşteri OTP'yi girip siparişi normal şekilde verir.
 *
 * Checkout WooCommerce tarafından AJAX'la yeniden çizildiği için olaylar
 * delegasyonla body'ye bağlanır; durum hidden input'ta (mcwc_otp_ref) taşınır.
 */
(function ($) {
	'use strict';

	if (typeof mcwc_params === 'undefined') {
		return;
	}

	function fields() {
		return {
			card:   $('#mcwc-card-number'),
			button: $('#mcwc-send-otp'),
			status: $('#mcwc-otp-status'),
			walletRow: $('#mcwc-wallet-row'),
			wallet: $('#mcwc-wallet'),
			otpRow: $('#mcwc-otp-row'),
			otp:    $('#mcwc-otp'),
			ref:    $('#mcwc-otp-ref')
		};
	}

	function setStatus(f, text, isError) {
		f.status.text(text).toggleClass('mcwc-error', !!isError);
	}

	// Kart alanına yalnızca rakam; 4'lü gruplama.
	$(document.body).on('input', '#mcwc-card-number', function () {
		var digits = $(this).val().replace(/\D/g, '').slice(0, 16);
		$(this).val(digits.replace(/(\d{4})(?=\d)/g, '$1 '));
		// Kart değişince önceki OTP bağlamı geçersiz.
		var f = fields();
		f.ref.val('');
		f.otpRow.addClass('mcwc-hidden');
		f.walletRow.addClass('mcwc-hidden');
		f.button.text(mcwc_params.i18n.send);
	});

	$(document.body).on('click', '#mcwc-send-otp', function (e) {
		e.preventDefault();
		var f = fields();
		var card = f.card.val().replace(/\D/g, '');

		if (card.length !== 16) {
			setStatus(f, mcwc_params.i18n.card_length, true);
			return;
		}

		f.button.prop('disabled', true);
		setStatus(f, mcwc_params.i18n.sending, false);

		$.post(mcwc_params.send_otp_url, {
			security: mcwc_params.nonce,
			card: card
		}).done(function (res) {
			if (!res || !res.success) {
				var msg = (res && res.data && res.data.message) ? res.data.message : 'Bir hata oluştu. Lütfen tekrar deneyin.';
				setStatus(f, msg, true);
				return;
			}
			f.ref.val(res.data.ref);

			// Cüzdanlar: tekse gizli kal, çoksa seçim iste.
			var wallets = res.data.wallets || [];
			f.wallet.empty();
			wallets.forEach(function (w) {
				// Aynı WalletId birden fazla ürünle dönebiliyor (örn. WalletId 1 → RESTO ve GIFTCARSI),
				// bu yüzden hem etiket hem de değer ürünü de içermeli; yoksa sunucu yanlış cüzdandan çeker.
				var name = w.WalletName || w.ProductName || ('Cüzdan #' + w.WalletId);
				if (w.WalletName && w.ProductName && w.WalletName !== w.ProductName) {
					name = w.WalletName + ' – ' + w.ProductName;
				}
				f.wallet.append($('<option>').val(w.WalletId + ':' + w.ProductId).text(name));
			});
			f.walletRow.toggleClass('mcwc-hidden', wallets.length <= 1);

			f.otpRow.removeClass('mcwc-hidden');
			f.otp.trigger('focus');
			f.button.text(mcwc_params.i18n.resend);
			setStatus(f, mcwc_params.i18n.sent, false);
		}).fail(function () {
			setStatus(f, 'Sunucuya ulaşılamadı. Lütfen tekrar deneyin.', true);
		}).always(function () {
			f.button.prop('disabled', false);
		});
	});
})(jQuery);
