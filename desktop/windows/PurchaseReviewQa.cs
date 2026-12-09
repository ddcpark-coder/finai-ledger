using System;
using System.IO;
using System.Linq;
using System.Text.Json;

namespace EIntegrator.Desktop;

/// <summary>Independent read-only native calculation of the shared synthetic purchase fixture.</summary>
internal static class PurchaseReviewQa
{
    private static (long Quantity,long Unit,long Rate) Line(JsonElement e)
    {
        var q=e.GetProperty("quantity").GetInt64();
        var u=e.GetProperty("unitCents").GetInt64();
        var r=e.GetProperty("taxPermille").GetInt64();
        if (q<1 || q>10000 || u<1 || u>100000000 || r is not (0 or 95 or 220))
            throw new InvalidDataException("Invalid synthetic purchase line");
        return (q,u,r);
    }

    private static (string Status,long Gross,long? Remaining) Review(JsonElement root,JsonElement stage)
    {
        var ordered=root.GetProperty("lines").EnumerateArray().Select(Line).ToArray();
        var invoiced=stage.GetProperty("invoice").EnumerateArray().Select(Line).ToArray();
        var received=stage.GetProperty("received").EnumerateArray().Select(x=>x.GetInt64()).ToArray();
        if (ordered.Length is <1 or >100 || ordered.Length!=invoiced.Length || ordered.Length!=received.Length)
            throw new InvalidDataException("Invalid synthetic purchase line count");
        bool variance=false,shortage=false;
        long gross=0;
        checked
        {
            for (int i=0;i<ordered.Length;i++)
            {
                if (received[i]<0 || received[i]>ordered[i].Quantity)
                    throw new InvalidDataException("Invalid receipt quantity");
                variance|=ordered[i]!=invoiced[i];
                shortage|=received[i]!=ordered[i].Quantity;
                var net=invoiced[i].Quantity*invoiced[i].Unit;
                gross+=net+(net*invoiced[i].Rate+500)/1000;
            }
        }
        var status=variance?"variance":shortage?"awaiting_receipts":"matched";
        var confirmed=stage.GetProperty("confirmed").GetBoolean();
        var allocated=stage.GetProperty("allocatedCents").GetInt64();
        if (allocated<0 || allocated>gross || (!confirmed && allocated!=0) || (confirmed && status!="matched"))
            throw new InvalidDataException("Invalid purchase settlement");
        return (status,gross,confirmed?gross-allocated:null);
    }

    public static bool SelfTest()
    {
        using var stream=typeof(PurchaseReviewQa).Assembly.GetManifestResourceStream("FinAI.QA.R60")
            ?? throw new InvalidDataException("Missing shared purchase fixture");
        using var document=JsonDocument.Parse(stream);
        var root=document.RootElement;
        if (root.GetProperty("schema").GetString()!="finai.purchase.qa.v1" ||
            !root.GetProperty("syntheticOnly").GetBoolean() || root.GetProperty("currency").GetString()!="EUR")
            return false;
        var stages=root.GetProperty("stages").EnumerateArray().ToArray();
        if (stages.Length!=5 || stages.Select(x=>x.GetProperty("id").GetString()).Distinct().Count()!=5) return false;
        foreach(var stage in stages)
        {
            var actual=Review(root,stage);
            var expected=stage.GetProperty("expectedRemainingCents");
            if (actual.Status!=stage.GetProperty("expectedStatus").GetString() ||
                actual.Gross!=root.GetProperty("expectedGrossCents").GetInt64() ||
                actual.Remaining!=(expected.ValueKind==JsonValueKind.Null?(long?)null:expected.GetInt64())) return false;
        }
        return true;
    }
}
