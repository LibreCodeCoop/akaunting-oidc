<?php
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

/** Persistent, disposable database regression; no provider requests or logins. */
use App\Models\Common\Company;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Modules\Oidc\Models\Provider;

require __DIR__.'/vendor/autoload.php';
$app=require __DIR__.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Laravel's console exception renderer may return zero for a standalone
// PHP fixture. A failed invariant must terminate with a non-zero status.
set_exception_handler(static function (Throwable $e): void {
    fwrite(STDERR, $e->getMessage().PHP_EOL);
    exit(1);
});
$sqlite=config('database.default')==='sqlite'
    &&config('database.connections.sqlite.database')===__DIR__.'/upgrade-fixture.sqlite';
$mysql=config('database.default')==='mysql'
    &&config('database.connections.mysql.read.host')===['db']
    &&config('database.connections.mysql.write.host')===['db']
    &&config('database.connections.mysql.database')==='oidc_upgrade_fixture'
    &&config('database.connections.mysql.username')==='fixture';
if ((!$sqlite&&!$mysql)||config('app.env')!=='production') {
    throw new RuntimeException('Not a disposable upgrade fixture');
}
function check(bool $condition,string $message):void
{
    if (!$condition) throw new RuntimeException($message);
}
$tables=['companies','migrations','oidc_providers','oidc_identities','oidc_sessions','oidc_audit_events'];
if ($argv[1]==='seed') {
    $source=getenv('UPGRADE_FIXTURE_SOURCE');
    check(in_array($source,['3.3.1','3.3.2'],true)&&config('version.patch')===substr($source,-1),'Expected source version');
    if($mysql)check(str_starts_with(DB::selectOne('SELECT VERSION() AS version')->version,'9.5.0'),'Wrong fixture database version');
    // Create the ordinary company through the native model, not the user or
    // accounting tables. The module remains disabled throughout this test.
    $company=new Company();
    $company->domain='fixture.example.test';
    $company->enabled=true;
    $company->saveQuietly();
    check($company->id===1,'Expected fixture company ID');
    if ($source==='3.3.1') {
        // Real 3.3.2 data migration: items created from invoice lines may
        // reference income categories. Each company must get its own default.
        $second=new Company();
        $second->domain='second.example.test';
        $second->enabled=true;
        $second->saveQuietly();
        check($second->id===2,'Expected second fixture company');
        foreach ([1,2] as $companyId) {
            $default=DB::table('categories')->insertGetId([
                'company_id'=>$companyId,'name'=>'General','type'=>'item',
                'color'=>'#000000','enabled'=>true,
            ]);
            $income=DB::table('categories')->insertGetId([
                'company_id'=>$companyId,'name'=>'Sales','type'=>'income',
                'color'=>'#000000','enabled'=>true,
            ]);
            DB::table('items')->insert([
                'company_id'=>$companyId,'name'=>'Legacy item','sku'=>'legacy',
                'category_id'=>$income,'sale_price'=>123.45,'purchase_price'=>67.89,
                'enabled'=>true,
            ]);
            DB::table('items')->insert([
                'company_id'=>$companyId,'name'=>'Correct item','sku'=>'correct',
                'category_id'=>$default,'sale_price'=>22.50,'purchase_price'=>11.25,
                'enabled'=>true,
            ]);
        }
    }
    $provider=Provider::create([
        'slug'=>'fixture','label'=>'Upgrade fixture',
        'issuer'=>'https://idp.example.test',
        'discovery_url'=>'https://idp.example.test/.well-known/openid-configuration',
        'client_id'=>'fixture-client','client_secret'=>'fixture-only',
        'endpoint_origins'=>[],'required_groups'=>['Fixture'],'group_mapping'=>[],
        'enabled'=>false,
    ]);
    DB::table('oidc_audit_events')->insert([
        'event'=>'upgrade-fixture','provider_id'=>$provider->id,'result'=>'fixture',
        'created_at'=>now(),
    ]);
    // Use a disabled marker, not a live identity; no corresponding user exists.
    $id=DB::table('oidc_identities')->insertGetId([
        'provider_id'=>$provider->id,'user_id'=>987654,'subject'=>'fixture-disabled-marker',
        'identity_hash'=>hash('sha256','fixture-disabled-marker'),
        'enabled'=>false,'oidc_only'=>true,'created_at'=>now(),'updated_at'=>now(),
    ]);
    DB::table('oidc_sessions')->insert([
        'id'=>'00000000-0000-4000-8000-000000000001',
        'provider_id'=>$provider->id,'identity_id'=>$id,'user_id'=>987654,
        'subject_hash'=>hash('sha256','fixture-disabled-marker'),
        'provider_revision'=>1,'expires_at'=>now()->subHour(),'revoked_at'=>now(),
        'created_at'=>now(),'updated_at'=>now(),
    ]);
    $snapshot=[];
    foreach ($tables as $table) $snapshot[$table]=DB::table($table)->orderBy('id')->get()->toArray();
    if($source==='3.3.1') {
        $snapshot['item_values']=DB::table('items')->select('id','company_id','sku','sale_price','purchase_price')->orderBy('id')->get()->toArray();
    }
    file_put_contents(__DIR__.'/upgrade-snapshot.json',json_encode($snapshot,JSON_THROW_ON_ERROR));
    echo "PERSISTED_FIXTURE_CREATED\n";
} else {
    check(config('version.patch')==='3','Expected target version');
    $snapshot=json_decode(file_get_contents(__DIR__.'/upgrade-snapshot.json'),true,512,JSON_THROW_ON_ERROR);
    foreach ($tables as $table) {
        check(json_encode(DB::table($table)->orderBy('id')->get())===json_encode($snapshot[$table]),"Unexpected change to $table");
    }
    if(getenv('UPGRADE_FIXTURE_SOURCE')==='3.3.1') {
        check(json_encode(DB::table('items')->select('id','company_id','sku','sale_price','purchase_price')->orderBy('id')->get())===json_encode($snapshot['item_values']),'Item ownership or amounts changed');
        foreach ([1,2] as $companyId) {
            $default=DB::table('categories')->where('company_id',$companyId)->where('type','item')->value('id');
            $setting=DB::table('settings')->where('company_id',$companyId)->where('key','default.item_category')->whereNull('deleted_at')->value('value');
            check((string)$setting===(string)$default,"Missing migrated default for company $companyId");
            $ids=DB::table('items')->where('company_id',$companyId)->pluck('category_id')->map(fn($id)=>(int)$id)->all();
            check($ids=== [(int)$default,(int)$default],"Items not migrated to own company category");
        }
        echo "MULTI_COMPANY_DATA_MIGRATION_OK\n";
    }
    $provider=Provider::where('slug','fixture')->firstOrFail();
    check($provider->client_secret==='fixture-only','Encryption key changed');
    check(!$provider->enabled&&!config('oidc.enabled'),'Module unexpectedly enabled');
    check(class_exists(\Modules\Oidc\Console\DisableIdentity::class),'Module not autoloadable');
    echo "PERSISTED_UPGRADE_OK\n";
}
