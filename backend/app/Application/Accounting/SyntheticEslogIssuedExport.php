<?php

namespace App\Application\Accounting;

use App\Domain\Accounting\SyntheticEslogInvoice;
use App\Domain\Accounting\SyntheticEslogSchema;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Read-only generation of the deliberately restricted QA subset. No delivery or artifact storage. */
final class SyntheticEslogIssuedExport
{
    private function require(bool $ok): void
    {
        if (!$ok) throw new DomainException('Invalid or unsupported synthetic issued e-SLOG source.');
    }

    private function cents(mixed $v,int $scale=2): int
    {
        $s=(string)$v;
        $this->require($v!==null && (bool)preg_match('/^([0-9]{1,8})(?:\.([0-9]{1,4}))?$/D',$s,$m));
        $f=str_pad($m[2]??'',4,'0');
        $this->require(trim(substr($f,$scale),'0')==='');
        return (int)$m[1]*(10**$scale)+(int)substr($f,0,$scale);
    }

    private function decimal(int $v,int $scale=2): string
    {
        $p=10**$scale;
        return intdiv($v,$p).'.'.str_pad((string)($v%$p),$scale,'0',STR_PAD_LEFT);
    }

    private function date(mixed $s): string
    {
        $this->require(is_string($s) && (bool)preg_match('/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D',$s) &&
            checkdate((int)substr($s,5,2),(int)substr($s,8,2),(int)substr($s,0,4)));
        return $s;
    }

    private function moa(int $code,int $cents): string
    {
        return '<S_MOA><C_C516><D_5025>'.$code.'</D_5025><D_5004>'.$this->decimal($cents).'</D_5004></C_C516></S_MOA>';
    }

    private function tax(int $rate): string
    {
        return '<S_TAX><D_5283>7</D_5283><C_C241><D_5153>VAT</D_5153></C_C241><C_C243><D_5278>'.
            $this->decimal($rate,1).'</D_5278></C_C243><D_5305>S</D_5305></S_TAX>';
    }

    private function dt(int $code,string $date): string
    {
        return '<S_DTM><C_C507><D_2005>'.$code.'</D_2005><D_2380>'.$date.'</D_2380></C_C507></S_DTM>';
    }

    private function party(string $role,string $name): string
    {
        $this->require((bool)preg_match('/^Synthetic e-SLOG partner ([1-9][0-9]{0,11})$/D',$name,$m));
        return '<G_SG2><S_NAD><D_3035>'.$role.'</D_3035><C_C082><D_3039>SYN-PART-'.$m[1].'</D_3039></C_C082>'.
            '<C_C080><D_3036>'.$name.'</D_3036></C_C080><D_3207>SI</D_3207></S_NAD></G_SG2>';
    }

    public function preview(int $company,int $actor,int $invoiceId): array
    {
        $this->require(app()->environment('local','testing') && config('finai.synthetic_eslog_intake_enabled',false) &&
            config('database.default')==='sqlite' && DB::connection()->getDriverName()==='sqlite' &&
            DB::connection()->getDatabaseName()===':memory:');
        return DB::transaction(function() use($company,$actor,$invoiceId) {
            $c=DB::table('companies')->where('id',$company)->where('active',true)->first();
            $this->require($c!==null && $c->tax_number===null && $c->country_code==='SI');
            foreach (['invoices.read','invoices.write'] as $permission) {
                $this->require(DB::table('company_user as m')->join('users as u','u.id','=','m.user_id')
                    ->join('roles as r','r.id','=','m.role_id')->join('permission_role as pr','pr.role_id','=','r.id')
                    ->join('permissions as p','p.id','=','pr.permission_id')->where('m.company_id',$company)
                    ->where('m.user_id',$actor)->where('m.status','active')->where('u.active',true)
                    ->whereNotNull('u.email_verified_at')->where('p.key',$permission)
                    ->where(fn($q)=>$q->whereNotIn('r.key',['owner','admin'])->orWhereNotNull('u.two_factor_confirmed_at'))->exists());
            }
            $i=DB::table('issued_invoices')->where('company_id',$company)->where('id',$invoiceId)->first();
            $this->require($i!==null && $i->status==='issued' && $i->issued_by!==null && $i->issued_at!==null &&
                $i->external_ref==='synthetic_eslog_qa' && $i->currency==='EUR' && $i->journal_id===null &&
                $i->sent_at===null && $i->paid_at===null && $i->delivery_method===null &&
                (bool)preg_match('/^SYN-ESL-[1-9][0-9]{0,11}$/D',(string)$i->number));
            $p=DB::table('partners')->where('company_id',$company)->where('id',$i->partner_id)->first();
            $this->require($p!==null && $p->status==='active' && $p->country_code==='SI' && $p->currency==='EUR' &&
                $p->tax_number===null && $p->vat_id===null && $p->registration_number===null &&
                $c->name!==$p->name && DB::table('partners')->where('company_id',$company)->where('name',$p->name)->count()===1);
            $issue=$this->date($i->issue_date);$delivery=$this->date($i->service_date);$due=$this->date($i->due_date);
            $this->require($due>=$issue);
            $ref=$i->number;
            $xml='<?xml version="1.0" encoding="UTF-8"?><Invoice xmlns="urn:eslog:2.00"><M_INVOIC Id="data">'.
                '<S_UNH><D_0062>'.$ref.'</D_0062><C_S009><D_0065>INVOIC</D_0065><D_0052>D</D_0052><D_0054>01B</D_0054><D_0051>UN</D_0051></C_S009></S_UNH>'.
                '<S_BGM><C_C002><D_1001>380</D_1001></C_C002><C_C106><D_1004>'.$ref.'</D_1004></C_C106></S_BGM>'.
                $this->dt(137,$issue).$this->dt(35,$delivery).$this->party('SE',$c->name).$this->party('BY',$p->name).
                '<G_SG7><S_CUX><C_C504><D_6347>2</D_6347><D_6345>EUR</D_6345></C_C504></S_CUX></G_SG7>'.
                '<G_SG8><S_PAT><D_4279>1</D_4279></S_PAT>'.$this->dt(13,$due).'</G_SG8>';
            $lines=DB::table('issued_invoice_lines')->where('issued_invoice_id',$invoiceId)->orderBy('line_no')->limit(101)->get();
            $this->require($lines->count()>=1 && $lines->count()<=100);
            $base=0;$vat=0;$buckets=[];$source=[];$seen=[];
            foreach ($lines as $l) {
                $no=(int)$l->line_no;$desc=$l->description;
                $qty=$this->cents($l->quantity,3);$price=$this->cents($l->unit_price);
                $net=$this->cents($l->net_amount);$tax=$this->cents($l->tax_amount);$rate=$this->cents($l->tax_rate,1);
                $this->require($no>=1 && $no<=999 && !isset($seen[$no]) &&
                    (bool)preg_match('/^Synthetic item [1-9][0-9]{0,5}$/D',$desc) &&
                    $this->cents($l->discount_percent)===0 && $qty>0 && $price>0 &&
                    $qty<=intdiv(9_999_999_999_000,$price) && $net>0 &&
                    $net===intdiv($qty*$price+500,1000) && in_array($rate,[50,95,220],true) &&
                    $this->cents($l->gross_amount)===$net+$tax && $l->tax_code_id===null &&
                    $l->revenue_account_id===null && $l->cost_center_id===null);
                $seen[$no]=true;
                $buckets[$rate]??=['baseCents'=>0,'vatCents'=>0];
                $buckets[$rate]['baseCents']+=$net;$buckets[$rate]['vatCents']+=$tax;
                $base+=$net;$vat+=$tax;
                $source[]=['lineNo'=>$no,'description'=>$desc,'quantityMilli'=>$qty,'unit'=>'C62','unitPriceCents'=>$price,
                    'netCents'=>$net,'ratePermille'=>$rate,'taxCents'=>$tax];
                $xml.='<G_SG26><S_LIN><D_1082>'.$no.'</D_1082></S_LIN>'.
                    '<S_IMD><D_7077>A</D_7077><C_C273><D_7008>'.$desc.'</D_7008></C_C273></S_IMD>'.
                    '<S_QTY><C_C186><D_6063>47</D_6063><D_6060>'.$this->decimal($qty,3).'</D_6060><D_6411>C62</D_6411></C_C186></S_QTY>'.
                    '<G_SG27>'.$this->moa(203,$net).'</G_SG27><G_SG29><S_PRI><C_C509><D_5125>AAA</D_5125><D_5118>'.
                    $this->decimal($price).'</D_5118></C_C509></S_PRI></G_SG29><G_SG34>'.$this->tax($rate).'</G_SG34></G_SG26>';
            }
            // Require canonical category rounding allocation, not merely balanced category totals.
            foreach ($buckets as $rate=>$b) {
                $rank=[];$floor=0;
                foreach ($source as $l) if ($l['ratePermille']===$rate) {
                    $product=$l['netCents']*$rate;$q=intdiv($product,1000);$floor+=$q;
                    $rank[]=['lineNo'=>$l['lineNo'],'floor'=>$q,'remainder'=>$product%1000,'actual'=>$l['taxCents']];
                }
                usort($rank,fn($a,$b)=>$b['remainder']<=>$a['remainder'] ?: $a['lineNo']<=>$b['lineNo']);
                $expected=intdiv($b['baseCents']*$rate+500,1000);
                $extra=$expected-$floor;
                $this->require($b['vatCents']===$expected && $extra>=0 && $extra<=count($rank));
                foreach ($rank as $n=>$l) $this->require($l['actual']===$l['floor']+($n<$extra?1:0));
            }
            $this->require($base===$this->cents($i->net_amount) && $vat===$this->cents($i->tax_amount) &&
                $base+$vat===$this->cents($i->gross_amount));
            $xml.='<S_UNS><D_0081>D</D_0081></S_UNS>';
            foreach ([79=>$base,389=>$base,176=>$vat,388=>$base+$vat,9=>$base+$vat] as $code=>$amount)
                $xml.='<G_SG50>'.$this->moa($code,$amount).'</G_SG50>';
            ksort($buckets,SORT_NUMERIC);
            foreach ($buckets as $rate=>$b) $xml.='<G_SG52>'.$this->tax($rate).$this->moa(125,$b['baseCents']).
                $this->moa(124,$b['vatCents']).'</G_SG52>';
            $xml.='</M_INVOIC></Invoice>';
            $roundtrip=SyntheticEslogInvoice::parse($xml);
            $normalized=array_map(function($l){unset($l['taxCents']);return $l;},$source);
            $this->require($roundtrip['reference']===$ref && $roundtrip['seller']['name']===$c->name &&
                $roundtrip['buyer']['name']===$p->name && $roundtrip['issueDate']===$issue &&
                $roundtrip['deliveryDate']===$delivery && $roundtrip['dueDate']===$due &&
                $roundtrip['netCents']===$base && $roundtrip['vatCents']===$vat &&
                $roundtrip['grossCents']===$base+$vat && $roundtrip['byRate']===$buckets &&
                $roundtrip['lines']===$normalized);
            $body=['companyId'=>$company,'actorId'=>$actor,'invoiceId'=>$invoiceId,'partnerId'=>(int)$p->id,
                'sourceLines'=>$source,'xmlSha256'=>hash('sha256',$xml),'roundtripSnapshot'=>$roundtrip['snapshot'],
                'netCents'=>$base,'vatCents'=>$vat,'grossCents'=>$base+$vat,'syntheticOnly'=>true,
                'officialSchemaValidated'=>false,'deliveryAllowed'=>false,'postingAllowed'=>false,'submissionAllowed'=>false];
            return $body+['snapshot'=>hash('sha256',json_encode($body,JSON_THROW_ON_ERROR)),'qaXml'=>$xml];
        });
    }

    /** Always recheck access, live source and the expected preview before reviewing XML. */
    public function reviewQaXml(int $company,int $actor,int $invoiceId,string $expected,
        array $creditXml,string $invoiceXsd,string $signatureXsd): array
    {
        $xml=$this->exportQaXml($company,$actor,$invoiceId,$expected);
        $review=SyntheticEslogSchema::review($xml,$creditXml,$invoiceXsd,$signatureXsd);
        return ['sourceSnapshot'=>$expected,'schemaReview'=>$review,
            'evidenceSha256'=>hash('sha256',$expected.$review['snapshot'])];
    }

    public function exportQaXml(int $company,int $actor,int $invoiceId,string $expected): string
    {
        $r=$this->preview($company,$actor,$invoiceId);
        $this->require(hash_equals($r['snapshot'],$expected));
        return $r['qaXml'];
    }
}
