{{-- The sizes and colours of pictures 60 and 67. A sheet is 794 of these px wide. mPDF reads it: only what it knows. --}}
body { font-family: inter; font-size: 15px; line-height: 23px; color: #1A1A1C; }
{{-- wrap: a word that is longer than its column is broken. Without it mPDF makes all letters of the table smaller. --}}
table { width: 100%; border-collapse: collapse; overflow: wrap; }
td { padding: 0; vertical-align: top; text-align: left; }
.ar, .ur { font-family: plexarabic; text-align: right; }
.kind { font-size: 14px; line-height: 22px; font-weight: bold; vertical-align: middle; }
.title td { padding: 0 12px 0 0; }
.title td.r { padding: 0 0 0 12px; }
.title td.r.more { padding-right: 18px; }
.title .t td { font-size: 26px; line-height: 33px; font-weight: bold; }
.title .t td.r { font-size: 25px; line-height: 36px; }
.three .title .t td, .three .title .t td.r { font-size: 18px; line-height: 27px; }
.title .between td, .title .between td.r { padding-top: 4px; font-size: 13px; line-height: 20px; color: #55555E; }
.title .call td, .title .call td.r { padding-top: 4px; padding-bottom: 12px; font-size: 13px; line-height: 20px; color: #55555E; }
.group td { padding: 13px 0 7px 0; font-size: 15px; line-height: 22px; font-weight: bold; color: #0C6B63; }
.group td.r.more { padding-right: 18px; }
.group td.l.next { padding-left: 18px; }
.line td { border-top: 0.26mm solid #DAD8D2; padding: 7px 18px 8px 0; line-height: 1.45; }
.line td.r { padding: 7px 0 8px 18px; }
.line td.next { border-left: 0.26mm solid #DAD8D2; }
.line td.l.next { padding-left: 18px; }
.line td.r.more { padding-right: 18px; }
.about { font-size: 13px; line-height: 18px; color: #55555E; }
.big { font-size: 18px; line-height: 26px; font-weight: bold; }
.three .big { font-size: 15px; line-height: 23px; }
.small { font-size: 13px; line-height: 19px; color: #55555E; }
.hands { margin-bottom: 16px; }
.hands td { font-size: 13px; line-height: 19px; color: #55555E; }
.hands .pic td { height: 54px; vertical-align: bottom; padding: 0 4px 5px 4px; }
.hands .name td { font-size: 14px; line-height: 21px; color: #1A1A1C; padding-top: 6px; }
.hands td.on { border-top: 0.3mm solid #1A1A1C; }
.typed { font-size: 24px; line-height: 32px; font-style: italic; color: #2B4C8C; }
.proof { background-color: #EFF5F3; border: 0.26mm solid #C6DAD5; border-radius: 3mm; padding: 12px 18px 13px 18px; }
.proof td { font-size: 13px; line-height: 20px; padding: 5px 0 0 0; }
.proof td.h { font-size: 14px; line-height: 22px; font-weight: bold; color: #0C6B63; padding: 0; }
.proof td.n { width: 150px; color: #45605B; }
.foot td { font-size: 12px; line-height: 18px; color: #55555E; }
@if ($isTight)
.title .call td, .title .call td.r { padding-bottom: 4px; }
.group td { padding-top: 7px; padding-bottom: 3px; }
.line td, .line td.r { padding-top: 3px; padding-bottom: 4px; }
.line td { line-height: 1.25; }
.big { font-size: 16px; line-height: 22px; }
.proof { padding-top: 8px; padding-bottom: 9px; }
.proof td { padding-top: 2px; }
@endif
