<?php

namespace App\Application\CRM;

use Illuminate\Support\Facades\DB;

/** CRM-specific QA database gate. File mode is test-process-only and never configured from env. */
final class CrmQaDatabase
{
    public static function allowed(): bool
    {
        if (!app()->environment('local','testing') || config('database.default')!=='sqlite' ||
            DB::connection()->getDriverName()!=='sqlite') return false;
        $db=DB::connection()->getDatabaseName();
        if ($db===':memory:') return true;
        if (!app()->environment('testing') || !function_exists('posix_geteuid') ||
            !is_string($db) || $db!==config('finai.synthetic_crm_qa_file')) return false;
        $tmp=realpath(sys_get_temp_dir());
        if ($tmp===false || !preg_match('~^'.preg_quote($tmp,'~').'/finai-crm-qa-[a-f0-9]{32}/ledger\\.sqlite$~D',$db))
            return false;
        $dir=dirname($db);
        clearstatcache(true,$dir);clearstatcache(true,$db);
        if (is_link($dir) || is_link($db) || realpath($dir)!==$dir || realpath($db)!==$db) return false;
        $d=@lstat($dir);$f=@lstat($db);$uid=posix_geteuid();
        return is_array($d) && is_array($f) &&
            ($d['mode'] & 0177777)===0040700 && ($f['mode'] & 0177777)===0100600 &&
            $d['uid']===$uid && $f['uid']===$uid && $f['nlink']===1;
    }
}
