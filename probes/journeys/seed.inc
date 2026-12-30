        // Synthetic fixture extension, only in the disposable test checkout.
        if (!str_starts_with((string) \Illuminate\Support\Facades\DB::connection()->getDatabaseName(), 'accounting_p8_tmp_') ||
            getenv('PHASE8_ALLOW_DISPOSABLE_DB') !== '1' || getenv('PHASE8_TEST_DB_HOST') !== '127.0.0.1') {
            throw new \RuntimeException('Disposable fixture required.');
        }
        $ij = json_decode(file_get_contents('FIXTURE_PATH'), true, 512, JSON_THROW_ON_ERROR);
        $ijVendor = $vendorService->save($company, $user, [
            'name_ar' => $ij['suppliers'][0][0], 'name_en' => $ij['suppliers'][0][1],
        ]);
        $target = Customer::create([
            'company_id' => $company->id, 'name_ar' => $ij['customers'][0][0],
            'name_en' => $ij['customers'][0][1], 'preferred_locale' => 'ar', 'created_by' => $user->id,
        ]);
        $ijLines = [];
        foreach (array_slice($ij['products'],0,3) as $spec) {
            $ijProduct = $catalogService->createProduct($company, [
                'name_ar' => $spec['ar'], 'name_en' => $spec['en'], 'sku' => $spec['code'],
                'product_type' => Product::TYPE_STOCK, 'track_stock' => true, 'track_expiry' => false,
                'base_unit_id' => $pieceUnit->id,
            ], $user->id);
            $ijLines[] = ['product_id' => $ijProduct->id,
                'product_unit_id' => ProductUnit::where('product_id',$ijProduct->id)->firstOrFail()->id,
                'item_description' => $spec['ar'], 'quantity' => $spec['available'], 'unit_cost' => $spec['buy']];
        }
        $ijReceipt = app(CreatePurchaseDraftAction::class)->execute($company,$user,[
            'vendor_id' => $ijVendor->id, 'currency_code' => 'ILS', 'exchange_rate' => '1',
            'vendor_invoice_number' => 'SYNTHETIC-IJ-01', 'purchase_date' => now()->toDateString(),
            'warehouse_id' => $warehouse->id, 'lines' => $ijLines,
        ]);
        app(PostPurchaseAction::class)->execute($ijReceipt, $user);
        \App\Models\DocumentSequence::where('company_id',$company->id)->where('document_type',\App\Models\DocumentSequence::TYPE_SALES_INVOICE)
            ->update(['reset_policy'=>'never','next_number'=>1048,'padding'=>4]);
        foreach(range(1048,1111) as $n) {
            $draft = app(CreateSalesInvoiceDraftAction::class)->execute($company,$user,[
                'customer_id'=>$target->id, 'currency_code'=>'ILS','exchange_rate'=>'1','issue_date'=>now()->toDateString(),
                'lines'=>[['product_id'=>$ijLines[0]['product_id'],'item_description'=>'Synthetic sale','quantity'=>'1','unit_price'=>in_array($n,[1050,1051])?'1280.00':'500.00','warehouse_id'=>$warehouse->id]],
            ]);
            $posted=app(PostSalesInvoiceAction::class)->execute($draft,$user);
            if ($posted->invoice_number !== "INV-$n") throw new \RuntimeException('Unexpected number');
            if ($n < 1052 || $n > 1055) {
                app(PostCustomerPaymentAction::class)->execute($company,$user,[
                    'customer_id'=>$target->id,'money_account_id'=>$cashAccount->id,'payment_date'=>now()->toDateString(),
                    'payment_method'=>'cash','amount'=>in_array($n,[1050,1051])?'800.00':'20.00','exchange_rate'=>'1','idempotency_key'=>'cpay_'.bin2hex(random_bytes(6)),
                    'allocations'=>[['sales_invoice_id'=>$posted->id,'allocated_amount'=>in_array($n,[1050,1051])?'800.00':'20.00']],
                ]);
                $refs[$n]=$posted->public_id;
            }
        }
        $viewer=new User(['name'=>'Invoice reader','email'=>'reader'.bin2hex(random_bytes(6)).'@example.test','password'=>Hash::make($rawPassword),'locale'=>'ar']);
        $viewer->email_verified_at=now(); $viewer->last_active_company_id=$company->id; $viewer->save();
        \App\Models\CompanyUser::create(['company_id'=>$company->id,'user_id'=>$viewer->id,'status'=>'active','is_owner'=>false,'joined_at'=>now(),'last_accessed_at'=>now()]);
        $viewer->givePermissionTo('sales.invoice.view');
        file_put_contents(dirname($credentialFile).'/reader.json',json_encode(['email'=>$viewer->email,'customer'=>$target->id,'refs'=>$refs,'date'=>now()->toDateString()]));
