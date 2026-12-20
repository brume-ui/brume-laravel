# 從 Dcat Admin 分階段移轉

1. 在測試環境還原資料庫，列出現有路由、管理員 guard、角色、選單、模型 scope、上傳磁碟與自訂擴充。保留原後台，為 Brume 指定獨立路徑、session 和管理表，先確認路由沒有重疊。
2. 按 README 安裝 Brume。先建立一個測試管理員，逐項映射角色和權限。舊的管理員 ID、密碼雜湊、路由權限與選單資料不能直接視為 Brume 授權。用低權限帳戶直接請求新增、編輯、刪除與匯出端點，確認均被拒絕。
3. 先移轉一個唯讀列表。例如執行 `php artisan brume:make Order`，檢查產生的欄位、索引與排序。把 Dcat Grid 的查詢限制留在伺服器端，逐一比對分頁、篩選與匯出筆數。自訂 HTML、JavaScript 與外掛需改用 Brume 顯示元件、動作或 React registry。
4. 逐一開啟寫入。將 Form 回呼中的業務規則抽至共用服務，保留交易與模型事件。確認 JSON 的 cast、空值、鍵值及列表能來回讀寫。對 HasMany 測試新增、排序、移除和偽造其他父紀錄的 ID。舊附件先維持原路徑與存取控制，另測新上傳、下載及刪除。
5. 切換前停止舊後台寫入，備份資料庫與檔案，記錄最後一筆操作並核對差異。切換入口後驗收登入、選單、列表、表單、匯出與操作紀錄。若需回退，先暫停新寫入，核對切換後異動，再恢復原路由及寫入權限。避免直接覆蓋切換後的業務資料。

## 設計 §8.2 的逐項遷移去向

同列的名稱共用一種遷移方式。括號中的原名只用於查找舊程式碼。每一列都需要依專案授權、資料型別和 UI 實際驗收，不能直接匯入 Dcat 類別。

| Dcat 原功能 | Brume 遷移方式與限制 |
| --- | --- |
| Text、Textarea、Email、Url、Mobile、Password、Hidden、Display、Number、Decimal、Currency、Date、Datetime、DateRange、DatetimeRange、Select、MultipleSelect、Radio、Checkbox、SwitchField、Tags | 用 Form 欄位重建。密碼要由主機雜湊，日期區間拆回欄位，金額用十進位字串。 |
| Image、MultipleImage、File、MultipleFile | 用上傳欄位及多檔設定，保留私人磁碟、刪除政策及附件授權。 |
| HasMany、SelectTable、MultipleSelectTable、dualListbox | 用 Repeater 的關聯模式或 RelationPicker。查詢與儲存都要檢查模型範圍。 |
| Ip、Tel、Id、Html、Rate、Slider、Range、Color、Icon、Time、Month、Year、TimeRange、Timezone、Listbox、Autocomplete、Tree、Editor、Markdown、Map、Captcha | 依型別選用 Form 控制項。Id 用唯讀展示，HTML 用受控元件，Listbox 可用靜態選項或遠端 OptionSource，兩者互斥。需要關聯列與附加欄位時使用關聯挑選器。 |
| KeyValue、ListField、ArrayField、Table、Embeds、Fieldset、Divide、Button、CascadeGroup | 字串對照用 keyValue，字串清單用 list，物件列用 repeater，其餘用巢狀欄位、區段和動作組合。 |
| CanCascadeFields、HasDepends、CanLoadFields、Tab、Row、Block、Nested、Embedded、表單事件、繼續編輯／新增／查看 | 用條件、依賴選項、區段、巢狀資料和儲存後導向。事件邏輯移入服務並測試回滾。 |
| Label、Badge、Button、Link、Image、Limit、ProgressBar、QRCode、Copyable、Downloadable、Expand、Modal、Table、Tree、DialogTree | Grid 欄位展示或列工具。複合對話框用頁面元件或 registry 重組。 |
| Editable、Input、Textarea、Select、Radio、Checkbox、SwitchDisplay、SwitchGroup、Orderable | 單欄行內編輯或排序。多欄聯動改用完整表單。 |
| Actions、DropdownActions、ContextMenuActions、行操作、批次操作、批次刪除、自訂 Action | 改用列、批次和工具動作，逐筆授權，回傳回饋。舊右鍵選單不直接載入。 |
| Equal、NotEqual、Like、Ilike、StartWith、EndWith、Gt、Lt、Ngt、Nlt、Between、WhereBetween、In、NotIn、FindInSet、Date、Day、Month、Year、Where、Hidden、Group、Scope、Newline、Layout | 用 Filters 建立查詢和布局，自訂 Where 僅用白名單和參數綁定。SQLite JSON1 比對陣列第一層字串，區分大小寫。 |
| Text、Select、MultipleSelect、SelectTable、MultipleSelectTable、Radio、Checkbox、DateTime 篩選輸入；Between、Checkbox、Equal、Gt、In、Input、Like、Lt、Ngt、Nlt、StartWith 表頭篩選 | 先建立篩選，再設定輸入與表頭位置，驗證查詢網址往返。 |
| 欄位切換、Excel、快速建立、快速搜尋、重新整理、每頁筆數、Selector、固定欄位、複合表頭、樹狀表格、拖曳排序 | Grid 工具、匯出、條件標籤、排序及樹。舊使用者欄位偏好另行搬移。 |
| Show 欄位、分隔線、HTML、Panel、關聯、工具列；Tree 排序、行操作、工具列 | 詳情頁與樹狀清單，另設讀取、排序及操作授權。 |
| Card、Box、Alert、Callout、Tab、Modal、Dropdown、Tooltip、Table、DialogForm、DialogTable、Markdown、Code | 用 Page 節點組合，Box 可用卡片，Tooltip 附於控制項。 |
| Metrics Bar、Card、Donut、Line、RadialBar、Round、SingleRound、圖表 | 用 bar、stat、donut、line、radial。特殊圓環外觀要自訂元件。 |
| 管理員、角色、路由權限、選單快取、設定、登入、記住我、多 guard、多應用 | 以 AppProfile 分開路由、認證及資料，重建角色與選單，重新登入。 |
| 主題色、橫式選單、側欄收合、深色模式、麵包屑 | 使用 Shell 版面設定與導航。 |
| 安裝、啟用、停用、更新、回滾、版本、匯入選單 | 用 Extensions Registry 重建，先測安裝與回滾。 |
| install、建立使用者、重設密碼、make、Model、Controller、Grid、Form、Show、語系、seed、Action、Form 產生器 | 從既有模型執行 brume:make。帳號管理依主機，額外腳手架和 seed 需獨立產生及審核。 |
| Repository、Eloquent、Query Builder、自訂來源、事件、語系、上傳設定 | 移植到應用服務、查詢、翻譯檔及磁碟設定，逐一比對。 |
| WebUploader、editor.md、TinyMCE、layer.js、SweetAlert、toastr、Lazy renderable、Terminal、Dump、admin:minify | 不載入舊腳本。改用現行上傳、編輯器、對話框、回饋及 Inertia 局部更新。終端機與偵錯輸出不移入正式後台。 |

例如舊欄位以文字處理標籤時，先確認資料是字串陣列並加上 Eloquent array cast，再替換表單宣告。

```php
// Dcat
$form->textarea('tags', '標籤');
// Brume
$form->list('tags', '標籤');
```

可執行 `php artisan brume:make Product --json-field=tags:list --json-field=attributes:keyValue`。未宣告且無法可靠推斷的結構保留註解，避免變更 JSON 型別。
