using System.Drawing;
using System.Globalization;
using System.Windows.Forms;

namespace EIntegrator.Desktop;

internal sealed class SyntheticJournalDetailDialog : Form
{
    internal SyntheticJournalDetailDialog(EncryptedLedgerStore.JournalDetail entry)
    {
        Text = "FinAI – temeljnica (sintetično)";
        StartPosition = FormStartPosition.CenterParent;
        Size = new Size(900,620);
        MinimumSize = new Size(640,420);
        BackColor = Color.FromArgb(8,23,36);
        ForeColor = Color.White;
        Font = new Font("Segoe UI",10);
        string Euros(long cents) => (cents / 100m).ToString("N2",CultureInfo.GetCultureInfo("sl-SI"));
        var heading = new Label { Dock = DockStyle.Fill, AutoEllipsis = true,
            Text = $"ID: {entry.Id}\nČas nastanka (UTC): {entry.CreatedUtc}\nOpis: {entry.Memo}\nSamo sintetični pregled" };
        var grid = new DataGridView { Dock = DockStyle.Fill, ReadOnly = true,
            AllowUserToAddRows = false, AllowUserToDeleteRows = false,
            RowHeadersVisible = false, AutoSizeColumnsMode = DataGridViewAutoSizeColumnsMode.Fill };
        foreach (var label in new[] {"Zap.","Konto","Breme EUR","Dobro EUR"})
            grid.Columns.Add(label,label);
        foreach (DataGridViewColumn column in grid.Columns)
            column.SortMode = DataGridViewColumnSortMode.NotSortable;
        foreach (var row in entry.Lines)
            grid.Rows.Add(row.Number,row.Account,Euros(row.DebitCents),Euros(row.CreditCents));
        var totals = new Label { Dock = DockStyle.Fill, AutoEllipsis = true,
            TextAlign = ContentAlignment.MiddleLeft,
            Text = $"Breme: {Euros(entry.DebitCents)} EUR  |  Dobro: {Euros(entry.CreditCents)} EUR  |  Uravnoteženo" };
        var close = new Button { Text = "Zapri", Dock = DockStyle.Right, Width = 100, DialogResult = DialogResult.OK };
        var bottom = new Panel { Dock = DockStyle.Fill };
        bottom.Controls.Add(totals);
        bottom.Controls.Add(close);
        var layout = new TableLayoutPanel { Dock = DockStyle.Fill, ColumnCount = 1, RowCount = 3, Padding = new Padding(16) };
        layout.RowStyles.Add(new RowStyle(SizeType.Absolute,100));
        layout.RowStyles.Add(new RowStyle(SizeType.Percent,100));
        layout.RowStyles.Add(new RowStyle(SizeType.Absolute,48));
        layout.Controls.Add(heading,0,0);
        layout.Controls.Add(grid,0,1);
        layout.Controls.Add(bottom,0,2);
        Controls.Add(layout);
        CancelButton = close;
        FormClosed += (_,_) => { grid.Rows.Clear(); heading.Text = ""; totals.Text = ""; };
    }
}
