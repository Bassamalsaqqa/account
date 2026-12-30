<?php
$appdir=realpath(__DIR__.'/candidate');
chdir($appdir);
if(!$appdir||is_file('.env'))exit(1);
foreach(['APP_ENV'=>'testing','APP_KEY'=>'base64:'.base64_encode(random_bytes(32)),'DB_CONNECTION'=>'sqlite','DB_DATABASE'=>':memory:','CACHE_STORE'=>'array','SESSION_DRIVER'=>'array','QUEUE_CONNECTION'=>'sync','LOG_CHANNEL'=>'stderr','MAIL_MAILER'=>'array'] as $k=>$v) {$_ENV[$k]=$_SERVER[$k]=$v;putenv("$k=$v");}
$_SERVER["APP_PACKAGES_CACHE"]=$_ENV["APP_PACKAGES_CACHE"]=__DIR__."/packages.php";
$_SERVER["APP_SERVICES_CACHE"]=$_ENV["APP_SERVICES_CACHE"]=__DIR__."/services.php";
require getenv('w').'/vendor/autoload.php';
$app=require $appdir.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$service=app(App\Services\Purchasing\PurchasingDocumentRenderer::class);
$line=['item_description'=>'ورق تصوير A4','sku'=>'ST-301','quantity'=>'4','unit_name'=>'قطعة','unit_cost'=>'19.20','discount'=>'1.21','discount_amount'=>'1.21','line_total'=>'75.59','total'=>'75.59'];
$data=['locale'=>'ar','type'=>'purchase','statement'=>null,'payments'=>[],'applications'=>[],'allocations'=>[],'with_cost'=>true,'company'=>['name'=>'شركة الأفق للاختبار'],'presentation'=>[],'vendor'=>['name'=>'شركة الورّاق'],'document'=>['number'=>'PUR-2026-0003','status'=>'posted','currency_code'=>'ILS','currency'=>'ILS','issue_date'=>'2026-12-30','due_date'=>'2027-01-05','posted_at'=>'2026-12-30 06:06','vendor_invoice_number'=>'IJ-AR-final','discount_scope'=>'document','subtotal'=>'127.30','discount_total'=>'2.00','total'=>'125.30','grand_total'=>'125.30'],'lines'=>[$line,array_replace($line,['item_description'=>'دفتر جامعي']),array_replace($line,['item_description'=>'علبة أقلام حبر'])]];
try{
$html=$service->html($data);
file_put_contents(__DIR__.'/full.html',$html);
file_put_contents(__DIR__.'/full.pdf',$service->pdf($data));
}catch(\Throwable $e){echo $e->getMessage(),PHP_EOL;exit(1);}
