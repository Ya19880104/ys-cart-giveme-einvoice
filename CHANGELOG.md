# Changelog

## 0.1.3 - 2026-12-22

**第一次使用前，請 Giveme 把網站主機的 IP 加入白名單。** 加入以前 Giveme 不會接受開立。設定頁和安裝步驟已經加上這一點。

**升級後請做兩件事**

1. 曾經把「預設課稅別」選成零稅率或免稅的店家，請到 Giveme 設定頁重新選一次並儲存。0.1.2 以前選了都會存回應稅。
2. 請到 YS CART 的發票設定，把「開立模式」選成手動，並關閉「取消訂單自動作廢」。本外掛還不支援這兩項自動處理，目前請在訂單頁手動開立和作廢；這兩項開著時，同一張訂單的自動出貨與購物金會停住。

### 開立

- 修正逾時或回應看不懂時，每小時會自動再送一次、可能開出兩張發票的問題。現在不會自動再送，發票紀錄會請店家先到 Giveme 後台查。
- Giveme 沒有接受開立、作廢或查詢時，改用中文寫原因和下一步，例如主機 IP 還沒有加入白名單（會寫出是哪個 IP）、帳號密碼不正確；認不出的原因照 Giveme 的原文。原本是英文開頭，也沒有寫怎麼處理。
- 主機 IP 不在白名單、帳號密碼或簽章不正確時，不再每小時自動再送。改好後請回訂單頁按一次開立。
- 修正其他被 Giveme 拒絕的發票，自動重試沒有上限、發票紀錄越積越多的問題。現在照 YS CART 發票設定的次數停止（預設最多 3 次）。
- 作廢沒有收到明確回覆時，改請店家先到 Giveme 後台查，不再顯示英文。

### 課稅別

- 修正「預設課稅別」「海外訂單課稅別」存不進去、每次都存回應稅與零稅率的問題。
- 搭配 YS CART 3.0.4 以上時，商品頁設成零稅率或免稅的商品照商品頁開立；其他商品、運費、手續費照「預設課稅別」。原本整張都照「預設課稅別」，免稅商品會開成應稅。
- 同一張訂單有兩種以上課稅別時不送出，發票紀錄會寫原因，以及要改設定或到 Giveme 後台分開開立。
- 課稅別欄位的說明改成實際的規則，並寫明海外訂單目前也照「預設課稅別」。

### 後台

- 設定頁改用 YS CART 3.x 的後台介面；2.x 維持原介面。已儲存的憑證、發票選項不用重新輸入。
- 搭配 YS CART 3.0.5 以上時，儲存成功只在右下角跳出通知；沒有完整儲存會跳出錯誤通知，並在表單內用紅字寫原因；已儲存的密碼解不開時，紅字寫在密碼欄下方，其他後台頁不再顯示提示框。較早的版本維持頁首提示框。
- 啟用狀態寫入失敗時顯示「設定未完整儲存」，不再顯示儲存成功。
- 修正在「電子發票供應商」頁打開 Giveme 後，畫面寫「已啟用」卻開不了發票的問題（第一次安裝，或先前在 Giveme 設定頁關閉過）。現在供應商頁和設定頁是同一個開關；升級後以供應商頁顯示的為準，請看一次是不是您要的狀態。
- 關閉 Giveme 並儲存後，改回到發票供應商頁並說明已停用。原本會停在「沒有存取權限」的頁面。
- 設定頁註明目前請在訂單頁手動開立。

### 日誌

- 「紀錄 Giveme API log」開關現在有作用：開啟時記錄每次送出和回應，關閉時只記錄錯誤。原本不論開關都會記錄。
- 日誌除了密碼和簽章，也遮住帳號、姓名、電話、地址、Email 和載具。

### 其他

- 內附的 YS Plugin Hub Client 更新為 2.0.11。

## 0.1.2 - 2026-07-28

- Stop the bundled YS Hub Client library from registering an invalid
  WooCommerce HPOS declaration from its vendor path.

## 0.1.1 - 2026-06-18

- Hydrate Giveme B2C random code from the query API when the issue API omits it.
- Preserve both issue and query raw payloads in invoice raw response for audit visibility.

## 0.1.0 - 2026-06-18

- Initial YS CART addon for Giveme electronic invoice provider.
- Added Giveme B2C/B2B issue, void, and query provider implementation.
- Added YS CART admin settings screen and YS Hub release package support.
