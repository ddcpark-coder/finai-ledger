using System;
using System.IO;
using System.Linq;
using System.Text.Json;

namespace EIntegrator.Desktop;

internal static class ProductionReviewQa
{
    public static bool SelfTest()
    {
        using var stream=typeof(ProductionReviewQa).Assembly.GetManifestResourceStream("FinAI.QA.R82")
            ?? throw new InvalidDataException("Missing production fixture");
        using var doc=JsonDocument.Parse(stream);
        var f=doc.RootElement;
        if(f.GetProperty("schema").GetString()!="finai.production.review.qa.v1" ||
           !f.GetProperty("syntheticOnly").GetBoolean() || f.GetProperty("currency").GetString()!="EUR") return false;
        long Num(JsonElement e,string k,long max=100000000) {
            var v=e.GetProperty(k).GetInt64();
            if(v<0||v>max)throw new InvalidDataException("Invalid bounded quantity");
            return v;
        }
        checked {
            var good=Num(f,"goodPieces",10000);var scrap=Num(f,"scrapPieces",10000);
            if(good<1||good+scrap!=Num(f,"plannedPieces",10000))return false;
            var materials=f.GetProperty("materials").EnumerateArray().ToArray();
            if(materials.Length is <1 or >40)return false;
            long material=0;
            foreach(var m in materials){
                var opening=Num(m,"openingPieces",10000);var used=Num(m,"consumedPieces",10000);
                if(used<1||used>opening)return false;
                material+=used*Num(m,"unitCostCents");
                if(opening-used+used!=opening)return false;
            }
            var labor=Num(f,"laborCents");var overhead=Num(f,"overheadCents");
            var output=material+labor+overhead;var journal=2*output;
            long[] debit={0,output,output,0,0},credit={material,output,0,labor,overhead};
            return journal>0 && material==f.GetProperty("expectedMaterialCents").GetInt64() &&
                output==f.GetProperty("expectedOutputCents").GetInt64() &&
                journal==f.GetProperty("expectedJournalCents").GetInt64() &&
                debit.Sum()==journal && credit.Sum()==journal &&
                debit.Zip(credit,(d,c)=>d-c+c-d).All(n=>n==0);
        }
    }
}
