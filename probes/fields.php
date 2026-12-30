<?php
use Illuminate\Support\Facades\Blade;
require getcwd().'/vendor/autoload.php';
$app=require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
foreach(['ar','en'] as $locale) {
    $app->setLocale($locale);
    $ar=$locale==='ar';
    $labels=$ar?['حقول الإدخال','اسم الزبون','مكتبة الندى','المبلغ','الحساب','الصندوق','ملاحظات','اكتب ملاحظة','دفعة من 170.00','أدخل مبلغًا لا يتجاوز 170.00.']:['Input fields','Customer name','Al Nada Books','Amount','Account','Cash drawer','Notes','Write a note','Payment against 170.00','Enter 170.00 or less.'];
    $html=Blade::render(<<<'BLADE'
    <section class="rounded-card bg-surface p-4 space-y-4">
    <h1 class="text-xl font-bold">{{ $labels[0] }}</h1>
    <div><x-input-label for="sampleName" :value="$labels[1]"/><x-text-input id="sampleName" class="w-full" :value="$labels[2]" /></div>
    <div><x-input-label for="sampleAmount">{{ $labels[3] }} (ILS)</x-input-label><x-text-input id="sampleAmount" inputmode="decimal" dir="ltr" value="170.00" class="font-bold w-full"/></div>
    <div><x-input-label for="sampleAccount" :value="$labels[4]"/><x-select-input id="sampleAccount" class="w-full"><option>{{ $labels[5] }}</option></x-select-input></div>
    <div><x-input-label for="sampleNotes" :value="$labels[6]"/><x-textarea-input id="sampleNotes" class="w-full" :placeholder="$labels[7]"/></div>
    <div><x-input-label for="sampleError">{{ $labels[8] }} (ILS)</x-input-label><x-text-input id="sampleError" class="w-full font-bold" dir="ltr" inputmode="decimal" value="190.00" aria-invalid="true" aria-describedby="sampleError-note"/><x-input-error id="sampleError-note" :messages="[$labels[9]]" /></div>
    </section>
    BLADE,compact('labels'));
    file_put_contents($argv[1].'/'.$locale.'.html',$html);
}
