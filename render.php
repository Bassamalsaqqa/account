<?php
require getenv('w').'/vendor/autoload.php';
$css = str_replace('{{ $accentColor }}','#1e3a8a',file_get_contents(getenv('w').'/resources/views/pdf/document-styles.blade.php'));
$text='فاتورة شراء PUR-2026-0003';
$body = '<!DOCTYPE html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><style>'.$css.'</style></head><body><table class="header-table"><tr><td style="width:55%">شركة الأفق للاختبار</td><td style="width:45%;text-align:left;"><h2>'.$text.'</h2><p>التاريخ: <span dir="ltr">2026-12-30</span></p><p>تاريخ الاستحقاق: 2027-01-05</p><p>تاريخ الترحيل: 2026-12-30</p></td></tr></table><p>'.$text.'</p><p>فاتورة شراء</p><p><strong dir="auto">ورق تصوير A4</strong></p><table width="100%"><tr><td><strong dir="auto">ورق تصوير A4</strong></td><td>دفتر جامعي</td><td>125.30 ILS</td></tr></table><p>رقم فاتورة المورد: QA-ABC-001</p></body></html>';
foreach([[true,true],[true,false],[false,true],[false,false]] as $i=>[$auto,$font]){
  $mpdf = new Mpdf\Mpdf(['mode'=>'utf-8','format'=>'A4','default_font'=>'dejavusans','margin_left'=>12,'margin_right'=>12,'margin_top'=>20,'margin_bottom'=>20,'autoScriptToLang'=>$auto,'autoLangToFont'=>$font,'tempDir'=>__DIR__.'/cache']);
  $mpdf->SetTitle($text);
  $mpdf->SetDirectionality('rtl');
  $mpdf->SetHTMLHeader('<div dir="rtl" style="font-size:9pt;border-bottom:1px solid #dce3ec;">'.$text.'</div>');
  $mpdf->SetHTMLFooter('<div style="text-align:center;font-size:9pt;direction:ltr;">{PAGENO} / {nbpg}</div>');
  $mpdf->WriteHTML($body);
  $mpdf->Output(__DIR__."/$i.pdf", "F");
  unset($mpdf);
}
