# YS CART Giveme E-Invoice

**v0.1.6 | Bundled YS Plugin Hub Client 2.0.11**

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

- **Giveme 有沒有啟用，看 YS CART 的「電子發票供應商」頁**（較舊的版本叫「供應商管理」）。Giveme 設定頁的開關和那一頁是同一個。啟用了但帳號、密碼空白或解不開時，後台會用紅字寫出原因，這時不會用 Giveme 開立。
- **YS CART 3.0.2 以上，付款後自動開立、取消或退款後自動作廢，照 YS CART 的發票設定。** 要自己開發票的店家，請把「開立模式」選成手動。較早的 YS CART 請在訂單頁手動開立和作廢，並關閉這兩項自動處理。
- **開始自動開立之前就付款的訂單，不會自動開立。** 這些訂單可能已經在 Giveme 後台開過發票。訂單頁會有說明，確認沒有開過再按開立。把「開立模式」從手動改成自動，或停用 Giveme 後再啟用，都從那時候重新算。
- **升級到 0.1.4 之前就取消或退款的訂單，不會自動作廢。** 訂單頁會有說明，要作廢請按「作廢」。
- **自動作廢沒有成功時，訂單頁會寫原因和下一步。** 這時發票還是已開立。
- **沒有收到 Giveme 明確回覆時，發票可能已經開立或作廢。** 這種情況不會自動再送。開立請先到 Giveme 後台查，確定沒有開立，再回訂單頁按一次開立；作廢請照畫面說明到 Giveme 後台處理。
- **一張發票只能有一種課稅別。** 同一張訂單有兩種以上課稅別時不會送出，發票紀錄會寫原因和處理方法。折扣沒有分攤到各商品的舊訂單，或總額帶小數的訂單，可能看不出商品的課稅別不同，這時整張照「預設課稅別」開立。
- **零稅率發票沒有送出通關方式註記。** 開立前請先向 Giveme 確認要不要另外補登。
- **海外訂單也照「預設課稅別」開立。** 目前 YS CART 沒有提供收件國家，「海外訂單課稅別」還用不到。
- **Giveme 沒有接受開立時，發票紀錄會用中文寫原因和下一步。** 自動開立被拒絕，或主機 IP 不在白名單、帳號密碼、簽章不正確時，不會自動再送，處理好後請回訂單頁按一次開立。手動開立因為其他原因被拒絕時，每小時自動重試，次數照 YS CART 的發票設定（預設最多 3 次）。

## 課稅別照哪裡

| 項目 | YS CART 3.0.4 以上 | 較早的 YS CART |
|---|---|---|
| 商品頁設成零稅率或免稅的商品 | 照商品頁 | 手動開立照「預設課稅別」；3.0.2 以上的自動開立照商品頁 |
| 其他商品 | 照「預設課稅別」 | 照「預設課稅別」 |
| 運費、手續費 | 照「預設課稅別」 | 照「預設課稅別」 |

商品和運費的課稅別不同時：

- 店裡只賣免稅商品：把「預設課稅別」改成免稅，商品和運費就會一起開成免稅。只賣零稅率商品時同理。
- 店裡也賣其他課稅別的商品：到 Giveme 後台分開開立，再回訂單頁按「已在發票平台手動開立」。

## 設定頁和 Giveme 文件的名稱對照

| 設定頁 | Giveme 文件 |
|---|---|
| 統一編號 | `uncode` |
| 帳號 | `idno` |
| API 密碼 | 簽章用的 password，不會直接送出 |
| Giveme 會員載具 | `orderCode` |
| 手機條碼、自然人憑證 | `phone` |
| 捐贈 | `donationCode`，並帶 `state=1` |

## 日誌

「記錄每次送出與回應」平常不用開，查問題時再打開；關閉時只記錄錯誤。帳號、密碼、簽章、姓名、電話、地址、Email 和載具都會遮住。

## Supported Invoice Flows

- B2C issue through Giveme `addB2C`.
- B2B issue through Giveme `addB2B`.
- Void through Giveme `cancelInvoice`.
- Automatic issue after payment and automatic void on cancellation or refund, following the YS CART invoice settings (YS CART 3.0.2+).
- Query through Giveme `query`.
- Carrier options: mobile barcode, citizen digital certificate, Giveme member carrier, and donation code.

Customer invoice file or print URL support is intentionally fail-closed until Giveme provides an official file/print API suitable for YS CART's secure customer invoice proxy.

## Release Policy

Public release packages contain only merchant-facing plugin files, public docs, public SDK/skill helpers, templates, and bundled runtime dependencies required for YS Hub registration. Development tests and build scripts are not included in the release zip.

## License

GPL v2 or later.
