=== MetropolCard for WooCommerce ===
Contributors: erayusta
Tags: woocommerce, payment, metropolcard, otp, turkey
Requires at least: 6.0
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 1.1.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

MetropolCard vPos-OTP odeme yontemi: kart numarasi + SMS ile gelen tek kullanimlik sifreyle checkout icinde odeme.

== Description ==
Musteri, MetropolCard kart numarasini girer; telefonuna gelen tek kullanimlik sifreyle (OTP) odemeyi checkout sayfasindan ayrilmadan tamamlar. Iptal/iade WooCommerce siparis ekranindan yapilir. Kart numaralari saklanmaz. HPOS uyumludur.

== Installation ==
1. Eklentiyi yukleyin ve etkinlestirin.
2. WooCommerce > Ayarlar > Odemeler > MetropolCard bolumune MetropolCard kimlik bilgilerinizi girin.

== Changelog ==
= 1.1.1 =
* Duzeltme: cuzdan secimi artik WalletId + ProductId ikilisiyle cozumleniyor. Ayni WalletId birden fazla urunle dondugunde (orn. WalletId 1 -> RESTO ve GIFTCARSI) musterinin sectigi degil listedeki ilk cuzdan kullaniliyordu.
* Siparis notlarinda tutarlar duz metin olarak yaziliyor (wc_price() HTML donduruyor, not icinde "&#8378;" olarak kaliyordu).
* Hata haritasina 8061 (Yetersiz Bakiye) eklendi; dokumanda yok, test ortaminda olculdu.
* Cuzdan listesinde etiket "WalletName - ProductName" olarak gosteriliyor; WalletName tum satirlarda ayni ("MARKET") donebildigi icin secenekler birbirinden ayirt edilemiyordu. Siparis notu da ayni etiketi kullaniyor.

= 1.1.0 =
* "Test modu kullanicilari" ayari: alan doluysa odeme yontemi yalnizca listelenen, giris yapmis kullanicilara gosterilir (canlida kisitli test icin). Bos birakilirsa davranis degismez.

= 1.0.0 =
* Ilk surum: OTP ile satis, cuzdan secimi, iptal/iade, test modu, maskeli loglama.
