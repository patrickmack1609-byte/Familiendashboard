# winzige gültige PDF (eine leere Seite mit Text) für die Aufnahme
objs=["<< /Type /Catalog /Pages 2 0 R >>","<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>"]
s=b"BT /F1 14 Tf 60 780 Td (Verdienstnachweis Dezember 2026 - Beispiel) Tj ET"
objs.append("<< /Length %d >>\nstream\n%s\nendstream"%(len(s),s.decode()))
objs.append("<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>")
out=b"%PDF-1.4\n"; offs=[]
for i,o in enumerate(objs,1):
    offs.append(len(out)); out+=("%d 0 obj\n%s\nendobj\n"%(i,o)).encode()
x=len(out); out+=("xref\n0 %d\n0000000000 65535 f \n"%(len(objs)+1)).encode()
for o in offs: out+=("%010d 00000 n \n"%o).encode()
out+=("trailer\n<< /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n"%(len(objs)+1,x)).encode()
open('/tmp/cop/nachweis.pdf','wb').write(out)
