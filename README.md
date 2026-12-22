# YS CART Giveme E-Invoice

**v0.1.3 | Bundled YS Plugin Hub Client 2.0.11**

Independent YS CART invoice provider addon for Giveme electronic invoices.

This addon registers the `giveme` invoice provider through the YS CART provider manifest lifecycle. It supports Giveme B2C issue, B2B issue, void, and query APIs. The admin screen uses the native YS CART admin shell and `.ysca-*` UI primitives.

## Requirements

- WordPress 6.0+
- PHP 8.1+
- YS CART 2.51.0+
- Giveme electronic invoice merchant credentials: `uncode`, `idno`, and API password

## Installation

1. Download the release zip.
2. Install it in WordPress through **Plugins > Add New > Upload Plugin**.
3. Activate **YS CART Giveme E-Invoice**.
4. Ask Giveme to add the IP address of your web host to its allowlist. Until then, Giveme refuses every request.（請 Giveme 把網站主機的 IP 加入白名單，加入以前 Giveme 不會接受開立。）
5. Open **YS CART > Electronic Invoice > Giveme** and enter the Giveme credentials.

## 使用前請先看

- **目前請在訂單頁手動開立和作廢。** 本外掛還不支援 YS CART 的自動開立與自動作廢。請到 YS CART 的發票設定，把「開立模式」選成手動，並關閉「取消訂單自動作廢」。這兩項開著時，發票不會自動開立或作廢，同一張訂單的自動出貨與購物金也會停住。
- **沒有收到 Giveme 明確回覆時，發票可能已經開立。** 這種情況不會自動再送。請先到 Giveme 後台查，確定沒有開立，再回訂單頁按一次開立。
- **一張發票只能有一種課稅別。** 同一張訂單有兩種以上課稅別時不會送出，發票紀錄會寫原因和處理方法。折扣沒有分攤到各商品的舊訂單，或總額帶小數的訂單，可能看不出商品的課稅別不同，這時整張照「預設課稅別」開立。
- **零稅率發票沒有送出通關方式註記。** 開立前請先向 Giveme 確認要不要另外補登。
- **海外訂單也照「預設課稅別」開立。** 目前 YS CART 沒有提供收件國家，「海外訂單課稅別」還用不到。
- **Giveme 沒有接受開立時，發票紀錄會用中文寫原因和下一步。** 主機 IP 不在白名單、帳號密碼或簽章不正確時不會自動再送，改好後請回訂單頁按一次開立。其他原因每小時自動重試，次數照 YS CART 的發票設定（預設最多 3 次）。

## 課稅別照哪裡

| 項目 | YS CART 3.0.4 以上 | 較早的 YS CART |
|---|---|---|
| 商品頁設成零稅率或免稅的商品 | 照商品頁 | 照「預設課稅別」 |
| 其他商品 | 照「預設課稅別」 | 照「預設課稅別」 |
| 運費、手續費 | 照「預設課稅別」 | 照「預設課稅別」 |

商品和運費的課稅別不同時：

- 店裡只賣免稅商品：把「預設課稅別」改成免稅，商品和運費就會一起開成免稅。只賣零稅率商品時同理。
- 店裡也賣其他課稅別的商品：到 Giveme 後台分開開立，再回訂單頁按「已在發票平台手動開立」。

## 日誌

「紀錄 Giveme API log」開啟時記錄每次送出和回應，關閉時只記錄錯誤。帳號、密碼、簽章、姓名、電話、地址、Email 和載具都會遮住。

## Supported Invoice Flows

- B2C issue through Giveme `addB2C`.
- B2B issue through Giveme `addB2B`.
- Void through Giveme `cancelInvoice`.
- Query through Giveme `query`.
- Carrier options: mobile barcode, citizen digital certificate, Giveme member carrier, and donation code.

Customer invoice file or print URL support is intentionally fail-closed until Giveme provides an official file/print API suitable for YS CART's secure customer invoice proxy.

## Release Policy

Public release packages contain only merchant-facing plugin files, public docs, public SDK/skill helpers, templates, and bundled runtime dependencies required for YS Hub registration. Development tests and build scripts are not included in the release zip.

## License

GPL v2 or later.
