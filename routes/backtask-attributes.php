<?php

use App\Backtask\ProjectAttributes;
use App\Http\Middleware\MemberFormCsrf;
use App\Http\ProjectScreenController;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Route;

Route::middleware(EncryptCookies::class)->group(function() {
    Route::get('{slug}/settings/projects/{project}/attributes',ProjectScreenController::class)->whereUuid('project')->defaults('screen','backtask-attributes');
    Route::prefix('api/workspaces/{slug}/projects/{project}/backtask-attributes')->whereUuid(['project','id'])->group(function(){
        Route::get('configuration',[\App\Backtask\ProjectConfiguration::class,'handle']);
        Route::post('configuration/{action}',[\App\Backtask\ProjectConfiguration::class,'handle'])->whereIn('action',['preview','apply'])->middleware(MemberFormCsrf::class);
        Route::post('configuration/restore/{backup}',[\App\Backtask\ProjectConfiguration::class,'handle'])->whereUuid('backup')->defaults('action','restore')->middleware(MemberFormCsrf::class);
        Route::get('display',[\App\Backtask\ProjectDisplay::class,'handle']);
        Route::patch('display',[\App\Backtask\ProjectDisplay::class,'handle'])->middleware(MemberFormCsrf::class);
        Route::get('custom-fields',[\App\Backtask\CustomFields::class,'handle']);
        Route::match(['POST','PATCH','DELETE'],'custom-fields/{id?}',[\App\Backtask\CustomFields::class,'handle'])->middleware(MemberFormCsrf::class);
        Route::get('{kind?}',[ProjectAttributes::class,'index'])->whereIn('kind',['types','categories','versions']);
        Route::match(['POST','PATCH','DELETE'],'{kind}/{id?}',[ProjectAttributes::class,'change'])->whereIn('kind',['types','categories','versions'])->middleware(MemberFormCsrf::class);
    });
});

Route::prefix('api/workspaces/{slug}/projects/{project}/states/{record}/replacement')->whereUuid(['project','record'])
    ->middleware(EncryptCookies::class)->group(function () {
        Route::get('/', App\Backtask\StateReplacement::class)->defaults('kind','states');
        Route::post('/', App\Backtask\StateReplacement::class)->defaults('kind','states')->middleware(MemberFormCsrf::class);
    });

Route::post('api/workspaces/{slug}/projects/{project}/states/{record}/position', [App\Backtask\StateReplacement::class,'position'])
    ->whereUuid(['project','record'])->defaults('kind','states')->middleware([EncryptCookies::class,MemberFormCsrf::class]);
