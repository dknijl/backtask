<!doctype html>
<html><head><meta charset="UTF-8"><title>{{ $title }}</title><style>
@page { margin:40pt }
body { font-family:"Plane Inter {{ $fontSet }}","Plane Japanese {{ $fontSet }}", sans-serif; font-size:11pt; line-height:1.48; color:#232528; overflow-wrap:break-word }
h1,h2,h3,h4,h5,h6 { page-break-after:avoid; margin:12pt 0 5pt }
.title {font-size:24pt;margin:0 0 20pt} h1 {font-size:20pt} h2 {font-size:16pt} h3 {font-size:14pt}
p {margin:0 0 6pt} ul,ol {padding-left:20pt} blockquote {border-left:2pt solid #b9bdc4;margin-left:0;padding-left:12pt}
pre,code {background:#f2f3f5} pre {padding:8pt;white-space:pre-wrap} table {border-collapse:collapse;max-width:100%}
td,th {border:.5pt solid #c9cbcf;padding:4pt 6pt} img {max-width:100%;max-height:450pt;object-fit:contain}
a {color:#006593} mark {background:#fff4ab}
</style></head><body><h1 class="title">{{ $title }}</h1>{!! $content !!}</body></html>
