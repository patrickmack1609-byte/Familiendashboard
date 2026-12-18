import json, math, os, shutil
from PIL import Image

OW, OH = 1536, 900
D = '/tmp/k3d/frames'; shutil.rmtree(D, ignore_errors=True); os.makedirs(D)
shots = {}
for k in 'ABC':
    im = Image.open(f'/tmp/k3d/render-{k}.png').convert('RGB')
    c = json.load(open(f'/tmp/k3d/screen-{k}.json'))
    xs = [p[0] for p in c]; ys = [p[1] for p in c]
    # App-Bild sauber in den Bildschirm setzen (perspektivisch, ohne Spiegelung)
    from PIL import ImageDraw, ImageEnhance, ImageFilter
    v0 = Image.open('/tmp/v/kueche/00000.jpg').convert('RGB')
    minx, miny = int(min(xs))-2, int(min(ys))-2; maxx, maxy = int(max(xs))+3, int(max(ys))+3
    bw, bh = maxx-minx, maxy-miny
    # QUAD: Quellpunkte für Ziel-Ecken (ol, ul, ur, or) -> inverse Abbildung über Hilfsbild
    big = v0.resize((bw*4, bh*4), Image.LANCZOS)
    q = [((c[i][0]-minx)*4, (c[i][1]-miny)*4) for i in (0, 3, 2, 1)]
    from PIL import Image as I
    import numpy as np
    def coeffs(dst, src):
        A=[];B=[]
        for (x,y),(X,Y) in zip(dst,src):
            A+=[[x,y,1,0,0,0,-X*x,-X*y],[0,0,0,x,y,1,-Y*x,-Y*y]]; B+=[X,Y]
        return np.linalg.solve(np.array(A,float),np.array(B,float)).tolist()
    W4,H4=v0.width,v0.height
    co=coeffs([q[0],q[3],q[2],q[1]],[(0,0),(W4,0),(W4,H4),(0,H4)])
    warped=v0.transform((bw*4,bh*4),I.PERSPECTIVE,co,I.BICUBIC).resize((bw,bh),I.LANCZOS)
    mask=I.new('L',(bw*4,bh*4),0); ImageDraw.Draw(mask).polygon(q,fill=255); mask=mask.resize((bw,bh),I.LANCZOS)
    warped=ImageEnhance.Brightness(warped).enhance(0.93)
    im.paste(warped,(minx,miny),mask)
    shots[k] = dict(im=im, cx=sum(xs)/4, cy=sum(ys)/4, sw=max(xs)-min(xs), sh=max(ys)-min(ys))
W0 = shots['A']['im'].width
f0 = {k: s['sw'] / s['im'].width for k, s in shots.items()}
A = shots['A']
offA = ((A['im'].width/2 - A['cx'])/A['sw'], (A['im'].height/2 - A['cy'])/A['sw'])
video0 = Image.open('/tmp/v/kueche/00000.jpg').convert('RGB')
print('f0', f0, 'offA', offA)

def view(k, f, off, bob):
    s = shots[k]; im = s['im']
    w = s['sw'] / f; h = w * OH / OW
    cx = s['cx'] + off[0]*s['sw']; cy = s['cy'] + off[1]*s['sw'] + bob*h
    w = min(w, im.width); h = min(h, im.height)
    x0 = max(0, min(cx - w/2, im.width - w)); y0 = max(0, min(cy - h/2, im.height - h))
    fr = im.resize((OW, OH), Image.LANCZOS, box=(x0, y0, x0 + w, y0 + h))
    # wo liegt der Bildschirm im Ausgabebild?
    sx = (s['cx'] - s['sw']/2 - x0) * OW / w; sy = (s['cy'] - s['sh']/2 - y0) * OH / h
    return fr, (sx, sy, s['sw']*OW/w, s['sh']*OH/h)

n = 0
def save(img):
    global n; img.save(f'{D}/{n:05d}.jpg', quality=88); n += 1

HOLD, N = 30, 110
fA = f0['A']
for i in range(HOLD + N + 1):
    t = 0 if i < HOLD else (i - HOLD) / N
    e = t*t*(3 - 2*t)
    f = fA * (1/fA) ** e                      # Bildschirmanteil wächst exponentiell bis 1
    eo = min(1, e / 0.25); eo = eo*eo*(3 - 2*eo)   # erst zum Display drehen
    off = (offA[0]*(1 - eo), offA[1]*(1 - eo))
    bob = math.sin(t*math.pi*9) * 0.006 * (1 - e)
    # Standbild wählen, mit Überblendung
    def pick(f):
        bands = [('A', f0['B']*1.2, f0['B']*1.6), ('B', f0['C']*1.25, f0['C']*1.6)]
        for k, lo, hi in bands:
            if f < lo: return [(k, 1.0)]
            if f < hi:
                a = (f - lo)/(hi - lo); nxt = 'B' if k == 'A' else 'C'
                return [(k, 1 - a), (nxt, a)]
        return [('C', 1.0)]
    layers = pick(f); img = None; rect = None
    for k, wgt in layers:
        fr, r = view(k, f, off, bob)
        img = fr if img is None else Image.blend(img, fr, wgt)
        rect = r
    # echtes App-Bild auf den Bildschirm legen
    a = min(1, max(0, (f - 0.35) / 0.3))
    if a > 0:
        sx, sy, sw, sh = rect
        if f > 0.97:  # zum Schluss ganz füllen
            k2 = (f - 0.97) / 0.03; sx, sy, sw, sh = sx*(1-k2), sy*(1-k2), sw + (OW - sw)*k2, sh + (OH - sh)*k2
        ov = video0.resize((max(1, round(sw)), max(1, round(sh))), Image.LANCZOS)
        layer = img.copy(); layer.paste(ov, (round(sx), round(sy)))
        img = Image.blend(img, layer, a)
    save(img)
Image.open(f'{D}/00000.jpg').save('/tmp/k3d/still-A.jpg')
src = '/tmp/v/kueche'
for fn in sorted(os.listdir(src))[1:]:
    shutil.copy(f'{src}/{fn}', f'{D}/{n:05d}.jpg'); n += 1
print('frames', n)
