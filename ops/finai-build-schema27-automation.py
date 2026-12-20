#!/usr/bin/env python3
"""Build a reviewable schema-27 gate candidate offline; never install on hosting."""
import argparse
import ast
import hashlib
import json
from pathlib import Path
import sys

PINS = {"finai-api-automation.py":"cd6fe86906bb9c4ac03b8434759c923114fc3dbc","finai-next44-activate-api.py":"4681e143ffff4bc6d919a515e508962cc1d52b9d","finai-next45-api-switch.py":"7f860efdba03bf51c83229a65f5bb7b64863c570","finai-laravel-release.py":"998cd704fbdc11b48b9a8b548827601a94bfef1a","finai-next44-db-snapshot.py":"4c18bfd1c3a3e3e06a7cc32153c70fa9c9f11cd0","finai-isolated-ssh-gate.py":"6758f0b0722590e97da091d0bb8abae8afbea08c"}
MIGRATIONS = ["2026_11_01_000001_create_identity_access_tables","2026_11_01_000002_create_accounting_core_tables","2026_11_02_000003_create_partners_tables","2026_11_02_000004_create_incoming_invoice_tables","2026_11_02_000005_create_ai_accounting_tables","2026_11_02_000006_create_issued_invoice_tables","2026_11_02_000007_create_banking_tables","2026_11_02_000008_create_vat_tables","2026_11_03_000009_create_tax_integration_tables","2026_11_03_000010_create_document_delivery_tables","2026_11_03_000011_create_catalog_tables","2026_11_03_000012_create_crm_tables","2026_11_03_000013_create_quote_tables","2026_11_03_000014_create_sales_order_tables","2026_11_03_000015_create_procurement_tables","2026_11_03_000016_create_inventory_tables","2026_11_03_000017_create_project_tables","2026_11_03_000018_create_user_workspace_preferences","2026_11_11_000019_create_demo_incoming_invoices","2026_11_11_000020_create_synthetic_documents","2026_11_12_000021_create_synthetic_receipt_sync_events","2026_11_13_000022_create_synthetic_ledger_scenarios","2026_11_14_000023_create_business_units_and_commerce_inbox","2026_11_15_000024_create_synthetic_crm_opportunities","2026_11_16_000025_create_crm_opportunity_business_units","2026_11_17_000026_create_synthetic_stock_plans","2026_12_01_000027_create_company_document_approval_policies"]
NEW_MIGRATION_SHA = '1f8d22c5173a37eb26b76ec73066146af9ab847bd61ae31a3d1f706ccfd4cff3'
GATE = 'finai-isolated-ssh-gate.py'

def blob(data):
    return hashlib.sha1(b'blob '+str(len(data)).encode('ascii')+b'\0'+data).hexdigest()

def once(source, old, new):
    if source.count(old)!=1:
        raise ValueError('unexpected pinned source structure')
    return source.replace(old,new,1)

def build(source, *, guarded=False):
    inputs={}
    for name,pin in PINS.items():
        p=source/name
        if p.is_symlink() or not p.is_file():
            raise ValueError('unsafe source file')
        data=p.read_bytes()
        if blob(data)!=pin:
            raise ValueError('source pin mismatch: '+name)
        inputs[name]=data.decode('utf-8')
    activation=inputs['finai-next44-activate-api.py']
    activation=once(activation,"metadata.get('table_count') != 122","metadata.get('table_count') != 123")
    activation=once(activation,"len(metadata.get('tables', [])) != 122","len(metadata.get('tables', [])) != 123\n            or 'company_document_approval_policies' not in metadata.get('tables', [])")
    activation=once(activation,"fetchColumn() !== 26","fetchColumn() !== 27")
    activation=once(activation,"fetchColumn() !== 122","fetchColumn() !== 123")
    marker="    echo 'PASS';\n} catch (Throwable $e) { exit(1); }"
    # Exact migration ledger and known additive table; do not read company rows.
    extra="""    $actual = $db->query('SELECT migration FROM migrations')->fetchAll(PDO::FETCH_COLUMN);
    sort($actual, SORT_STRING);
    if ($actual !== json_decode('__MIGRATIONS_JSON__',true,32,JSON_THROW_ON_ERROR)) exit(1);
    $columns=$db->query("SELECT COLUMN_NAME FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='company_document_approval_policies' ORDER BY ORDINAL_POSITION")->fetchAll(PDO::FETCH_COLUMN);
    if ($columns!==['company_id','default_mode','overrides','version','created_at','updated_at']) exit(1);
    // Routine publication must not require migration privileges or broad grants.
    $scope=chr(96).str_replace('_',chr(92).'_','einteg86_finai_dev').chr(96).'.*';
    $userA=chr(96).'einteg86_fapi'.chr(96).'@'.chr(96).'localhost'.chr(96);
    $userB="'einteg86_fapi'@'localhost'";
    $rights=[];
    foreach ($db->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
        if (stripos($grant,'WITH GRANT OPTION')!==false || !preg_match('/^GRANT (.+?) ON (.+?) TO (.+)$/iD',$grant,$parts)) exit(1);
        $principal=$parts[3];
        if ($principal!==$userA && $principal!==$userB && !str_starts_with($principal,$userA.' ') && !str_starts_with($principal,$userB.' ')) exit(1);
        if ($parts[2]==='*.*') {
            if (strtoupper($parts[1])!=='USAGE') exit(1);
        } else {
            if ($parts[2]!==$scope) exit(1);
            $found=array_map('trim',explode(',',strtoupper($parts[1])));
            if (array_diff($found,['SELECT','INSERT','UPDATE','DELETE','SHOW VIEW','LOCK TABLES'])) exit(1);
            $rights=array_merge($rights,$found);
        }
    }
    if (array_diff(['SELECT','INSERT'],$rights)) exit(1);
"""
    extra=extra.replace('__MIGRATIONS_JSON__',json.dumps(MIGRATIONS,separators=(',',':')))
    activation=once(activation,marker,extra+marker)
    inputs['finai-next44-activate-api.py']=activation
    snapshot=inputs['finai-next44-db-snapshot.py']
    snapshot=once(snapshot,'EXPECTED_TABLES = 122','EXPECTED_TABLES = 123')
    snapshot=once(snapshot,'EXPECTED_MIGRATIONS = 26','EXPECTED_MIGRATIONS = 27')
    snapshot=once(snapshot,'expected 122-table baseline','expected 123-table baseline')
    snapshot=once(snapshot,"or data['migrations'] != EXPECTED_MIGRATIONS","or data['migrations'] != EXPECTED_MIGRATIONS\n            or 'company_document_approval_policies' not in data['tables']")
    inputs['finai-next44-db-snapshot.py']=snapshot
    automation=inputs['finai-api-automation.py']
    if guarded:
        candidate=source/'finai-api-guarded.py'
        if candidate.is_symlink() or not candidate.is_file():
            raise ValueError('unsafe guarded source')
        raw=candidate.read_bytes()
        if blob(raw)!='117f4b682afde26a166f27e4530c6a0b912c6e53':
            raise ValueError('guarded API pin mismatch')
        automation=raw.decode('utf-8')
    old='    if not migration_rows(old) or migration_rows(old) != migration_rows(new):'
    new=('    expected = '+repr(['database/migrations/'+n+'.php' for n in MIGRATIONS])+'\n'
         '    before, after = migration_rows(old), migration_rows(new)\n'
         '    if (sorted(before) != expected or before != after\n'
         '            or before.get(expected[-1]) != '+repr(NEW_MIGRATION_SHA)+'):' )
    automation=once(automation,old,new)
    # Wire protocol and v1 approval marker remain unchanged for existing CI clients.
    inputs['finai-api-automation.py']=automation
    gate=inputs.pop(GATE)
    gate=once(gate,' / "automation-v1"',' / "automation-v2"')
    for name,data in inputs.items():
        gate=once(gate,PINS[name],blob(data.encode('utf-8')))
    out={'automation-v2/'+name:data.encode('utf-8') for name,data in inputs.items()}
    out[GATE]=gate.encode('utf-8')
    for data in out.values():
        ast.parse(data)
    return out

def main():
    parser=argparse.ArgumentParser()
    parser.add_argument('--source',type=Path,default=Path(__file__).resolve().parent)
    parser.add_argument('--output',type=Path,required=True)
    parser.add_argument('--guarded', action='store_true')
    args=parser.parse_args()
    files=build(args.source, guarded=args.guarded)
    # Only a new local build directory; not an installation command.
    args.output.mkdir(mode=0o700,parents=False,exist_ok=False)
    (args.output/'automation-v2').mkdir(mode=0o700)
    for name,data in sorted(files.items()):
        p=args.output/name
        with p.open('xb') as f:
            f.write(data)
        p.chmod(0o600 if name!=GATE else 0o700)
    manifest={'schema':27,'files':{name:{'sha256':hashlib.sha256(data).hexdigest(),'git_blob':blob(data)} for name,data in sorted(files.items())}}
    (args.output/'manifest.json').write_text(json.dumps(manifest,sort_keys=True,indent=2)+'\n')
    print('FINAI_SCHEMA27_CANDIDATE_BUILT=PASS')

if __name__=='__main__':
    sys.exit(main())
