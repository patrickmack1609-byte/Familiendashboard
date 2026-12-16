import bpy, math, json, sys
from mathutils import Vector
from bpy_extras.object_utils import world_to_camera_view

SHOT = sys.argv[-4]
RES = (int(sys.argv[-3]), int(sys.argv[-2]))
SAMPLES = int(sys.argv[-1])
SCREEN_IMG = '/tmp/scene/screen.jpg'

bpy.ops.wm.read_factory_settings(use_empty=True)
sc = bpy.context.scene

def mat(name, color, rough=0.5, metal=0.0, spec=0.5):
    m = bpy.data.materials.new(name); m.use_nodes = True
    b = m.node_tree.nodes['Principled BSDF']
    b.inputs['Base Color'].default_value = (*color, 1)
    b.inputs['Roughness'].default_value = rough
    b.inputs['Metallic'].default_value = metal
    return m

def srgb(h):
    h = h.lstrip('#'); c = [int(h[i:i+2], 16) / 255 for i in (0, 2, 4)]
    return tuple(x / 12.92 if x <= 0.04045 else ((x + 0.055) / 1.055) ** 2.4 for x in c)

def box(name, x0, x1, y0, y1, z0, z1, m, bevel=0.0):
    bpy.ops.mesh.primitive_cube_add(size=1, location=((x0+x1)/2, (y0+y1)/2, (z0+z1)/2))
    o = bpy.context.object; o.name = name; o.scale = (x1-x0, y1-y0, z1-z0)
    bpy.ops.object.transform_apply(scale=True)
    if bevel:
        bv = o.modifiers.new('bv', 'BEVEL'); bv.width = bevel; bv.segments = 3
    o.data.materials.append(m)
    for p in o.data.polygons: p.use_smooth = bool(bevel)
    return o

def node_mat(name, build):
    m = bpy.data.materials.new(name); m.use_nodes = True
    nt = m.node_tree; build(nt, nt.nodes['Principled BSDF']); return m

# ---------- Materialien ----------
def plaster(nt, b):
    n = nt.nodes; l = nt.links
    tc = n.new('ShaderNodeTexCoord'); noise = n.new('ShaderNodeTexNoise'); noise.inputs['Scale'].default_value = 60; noise.inputs['Detail'].default_value = 8
    bump = n.new('ShaderNodeBump'); bump.inputs['Strength'].default_value = 0.04
    l.new(tc.outputs['Object'], noise.inputs['Vector']); l.new(noise.outputs['Fac'], bump.inputs['Height']); l.new(bump.outputs['Normal'], b.inputs['Normal'])
    ramp = n.new('ShaderNodeValToRGB'); ramp.color_ramp.elements[0].color = (*srgb('#e3ddd3'), 1); ramp.color_ramp.elements[1].color = (*srgb('#ece7df'), 1)
    l.new(noise.outputs['Fac'], ramp.inputs['Fac']); l.new(ramp.outputs['Color'], b.inputs['Base Color'])
    b.inputs['Roughness'].default_value = 0.85
M_WALL = node_mat('wand', plaster)

def oak(nt, b):
    n = nt.nodes; l = nt.links
    tc = n.new('ShaderNodeTexCoord'); mp = n.new('ShaderNodeMapping'); mp.inputs['Scale'].default_value = (1, 6, 1)
    br = n.new('ShaderNodeTexBrick'); br.inputs['Scale'].default_value = 1.2; br.inputs['Mortar Size'].default_value = 0.004; br.inputs['Brick Width'].default_value = 1.4; br.inputs['Row Height'].default_value = 0.18
    br.inputs['Color1'].default_value = (*srgb('#b8895c'), 1); br.inputs['Color2'].default_value = (*srgb('#a87a4f'), 1); br.inputs['Mortar'].default_value = (*srgb('#6e4f32'), 1)
    wave = n.new('ShaderNodeTexWave'); wave.inputs['Scale'].default_value = 3; wave.inputs['Distortion'].default_value = 8; wave.inputs['Detail'].default_value = 4
    mix = n.new('ShaderNodeMix'); mix.data_type = 'RGBA'; mix.blend_type = 'MULTIPLY'; mix.inputs['Factor'].default_value = 0.25
    l.new(tc.outputs['Object'], mp.inputs['Vector']); l.new(mp.outputs['Vector'], br.inputs['Vector']); l.new(mp.outputs['Vector'], wave.inputs['Vector'])
    l.new(br.outputs['Color'], mix.inputs['A']); l.new(wave.outputs['Color'], mix.inputs['B']); l.new(mix.outputs['Result'], b.inputs['Base Color'])
    b.inputs['Roughness'].default_value = 0.42
M_OAK = node_mat('eiche', oak)

def tiles(nt, b):
    n = nt.nodes; l = nt.links
    tc = n.new('ShaderNodeTexCoord'); mp = n.new('ShaderNodeMapping'); mp.inputs['Rotation'].default_value = (math.pi/2, 0, 0)
    br = n.new('ShaderNodeTexBrick'); br.inputs['Scale'].default_value = 1; br.inputs['Mortar Size'].default_value = 0.0025; br.inputs['Brick Width'].default_value = 0.15; br.inputs['Row Height'].default_value = 0.075; br.offset = 0.5
    br.inputs['Color1'].default_value = (*srgb('#f3f1ec'), 1); br.inputs['Color2'].default_value = (*srgb('#efece6'), 1); br.inputs['Mortar'].default_value = (*srgb('#cfc9be'), 1)
    bump = n.new('ShaderNodeBump'); bump.inputs['Strength'].default_value = 0.3; bump.invert = True
    l.new(tc.outputs['Object'], mp.inputs['Vector']); l.new(mp.outputs['Vector'], br.inputs['Vector'])
    l.new(br.outputs['Color'], b.inputs['Base Color']); l.new(br.outputs['Fac'], bump.inputs['Height']); l.new(bump.outputs['Normal'], b.inputs['Normal'])
    b.inputs['Roughness'].default_value = 0.12
M_TILE = node_mat('fliesen', tiles)

def quartz(nt, b):
    n = nt.nodes; l = nt.links
    noise = n.new('ShaderNodeTexNoise'); noise.inputs['Scale'].default_value = 3; noise.inputs['Detail'].default_value = 12; noise.inputs['Distortion'].default_value = 2
    ramp = n.new('ShaderNodeValToRGB'); ramp.color_ramp.elements[0].position = 0.45; ramp.color_ramp.elements[0].color = (*srgb('#f1eee9'), 1); ramp.color_ramp.elements[1].position = 0.75; ramp.color_ramp.elements[1].color = (*srgb('#d9d4cc'), 1)
    l.new(noise.outputs['Fac'], ramp.inputs['Fac']); l.new(ramp.outputs['Color'], b.inputs['Base Color'])
    b.inputs['Roughness'].default_value = 0.18
M_TOP = node_mat('quarz', quartz)

M_GREEN = mat('lack_gruen', srgb('#2c3b35'), 0.55)
M_CARC = mat('korpus', srgb('#1f2825'), 0.7)
M_WHITE = mat('lack_weiss', srgb('#f1eee8'), 0.45)
M_BRASS = mat('messing', srgb('#c29a5f'), 0.28, 1.0)
M_BLACK = mat('petg_schwarz', srgb('#141518'), 0.6)
M_LAMP = mat('lampe', srgb('#1c1c1c'), 0.35, 0.6)
M_CERAMIC = mat('keramik', srgb('#ece8e1'), 0.3)
M_STEEL = mat('stahl', srgb('#c9ced4'), 0.25, 1.0)
M_LEAF = mat('blatt', srgb('#3f6b3a'), 0.5)
M_BOARD = node_mat('brett', oak)
M_CEIL = mat('decke', srgb('#f2efea'), 0.9)
def emis(name, col, strength):
    m = bpy.data.materials.new(name); m.use_nodes = True; nt = m.node_tree
    for nd in list(nt.nodes):
        if nd.type != 'OUTPUT_MATERIAL': nt.nodes.remove(nd)
    e = nt.nodes.new('ShaderNodeEmission'); e.inputs['Color'].default_value = (*col, 1); e.inputs['Strength'].default_value = strength
    nt.links.new(e.outputs['Emission'], nt.nodes['Material Output'].inputs['Surface']); return m

# ---------- Raum ----------
box('boden', -4, 4, -5, 0, -0.02, 0, M_OAK)
# Rückwand mit Fensteröffnung (tiefe Laibung)
WX0, WX1, WZ0, WZ1 = -0.2, 0.55, 1.5, 2.3
box('wand_l', -4, WX0, 0, 0.25, 0, 2.7, M_WALL)
box('wand_r', WX1, 4, 0, 0.25, 0, 2.7, M_WALL)
box('wand_u', WX0, WX1, 0, 0.25, 0, WZ0, M_WALL)
box('wand_o', WX0, WX1, 0, 0.25, WZ1, 2.7, M_WALL)
box('decke', -4, 4, -5, 0.05, 2.7, 2.75, M_CEIL)
box('wand_links', -2.35, -2.3, -5, 0.05, 0, 2.7, M_WALL)

# Hochschrank links (Kühlschrank)
box('hoch_korpus', -2.3, -1.45, -0.62, 0, 0, 2.3, M_GREEN, 0.003)
gap = 0.004
box('hoch_tuer1', -2.3+gap, -1.875-gap/2, -0.64, -0.62, 0.92, 2.3-gap, M_GREEN, 0.003)
box('hoch_tuer2', -1.875+gap/2, -1.45-gap, -0.64, -0.62, 0.92, 2.3-gap, M_GREEN, 0.003)
box('hoch_unten', -2.3+gap, -1.45-gap, -0.64, -0.62, 0.1, 0.92-gap, M_GREEN, 0.003)
for x in (-1.895, -1.855):
    bpy.ops.mesh.primitive_cylinder_add(radius=0.006, depth=0.3, location=(x, -0.665, 1.5)); bpy.context.object.data.materials.append(M_BRASS)
bpy.ops.mesh.primitive_cylinder_add(radius=0.006, depth=0.3, location=(-1.875, -0.665, 0.85), rotation=(0, math.pi/2, 0)); bpy.context.object.data.materials.append(M_BRASS)

# Unterschränke + Arbeitsplatte
box('sockel', -1.45, 2.8, -0.55, 0, 0, 0.1, M_CARC)
w = 0.6; x = -1.45
while x < 2.8 - 0.01:
    x1 = min(x + w, 2.8)
    box('front', x+gap, x1-gap, -0.62, -0.6, 0.1+gap, 0.88-gap, M_GREEN, 0.003)
    bpy.ops.mesh.primitive_cylinder_add(radius=0.006, depth=0.22, location=((x+x1)/2, -0.645, 0.82), rotation=(0, math.pi/2, 0)); bpy.context.object.data.materials.append(M_BRASS)
    x = x1
box('unterschrank', -1.45, 2.8, -0.6, 0, 0.1, 0.88, M_CARC)
box('platte', -1.45, 2.8, -0.64, 0, 0.88, 0.92, M_TOP, 0.004)
box('fliesen', -1.45, 2.8, -0.012, 0, 0.92, 1.42, M_TILE)

# Oberschränke rechts
box('ober_korpus', 0.75, 2.8, -0.35, 0, 1.55, 2.3, M_WHITE)
x = 0.75
while x < 2.8 - 0.01:
    x1 = min(x + 0.5, 2.8)
    box('ober_front', x+gap, x1-gap, -0.37, -0.35, 1.55+gap, 2.3-gap, M_WHITE, 0.003)
    x = x1
bpy.ops.mesh.primitive_plane_add(size=1, location=(1.775, -0.2, 1.545)); led = bpy.context.object; led.scale = (2.0, 0.02, 1); led.rotation_euler = (math.pi, 0, 0)
led.data.materials.append(emis('led', srgb('#ffe2b8'), 18))

# Wandboard + Pflanze links neben dem Display
box('wandboard', -1.02, -0.76, -0.2, 0, 1.38, 1.405, M_BOARD, 0.003)
bpy.ops.mesh.primitive_cylinder_add(radius=0.042, depth=0.085, location=(-0.89, -0.1, 1.4475)); bpy.context.object.data.materials.append(M_CERAMIC)
bv = bpy.context.object.modifiers.new('b', 'BEVEL'); bv.width = 0.01; bv.segments = 3
import random; random.seed(4)
for i in range(16):
    a = random.uniform(0, 2*math.pi); tilt = random.uniform(0.25, 0.9); L = random.uniform(0.07, 0.12)
    bpy.ops.mesh.primitive_uv_sphere_add(radius=1, location=(-0.89 + math.cos(a)*0.02, -0.1 + math.sin(a)*0.02, 1.5))
    lf = bpy.context.object; lf.scale = (0.022, 0.005, L/2)
    lf.rotation_euler = (math.sin(a)*tilt, -math.cos(a)*tilt*0+math.cos(a)*tilt, a)
    lf.location.z += L*0.35; lf.location.x += math.cos(a)*L*0.3; lf.location.y += math.sin(a)*L*0.3
    lf.data.materials.append(M_LEAF); bpy.ops.object.shade_smooth()

# Display (Gehäuse 173,5 x 108,5 x 36 mm, Bildfläche 154 x 86 mm)
DX, DZ = -0.55, 1.56
box('gehaeuse', DX-0.08675, DX+0.08675, -0.036, 0, DZ-0.05425, DZ+0.05425, M_BLACK, 0.004)
bpy.ops.mesh.primitive_plane_add(size=1, location=(DX, -0.0365, DZ)); scr = bpy.context.object; scr.name = 'bildschirm'
scr.scale = (0.154, 0.0864, 1); scr.rotation_euler = (math.pi/2, 0, 0)
bpy.ops.object.transform_apply(scale=True, rotation=True)
ms = bpy.data.materials.new('bildschirm'); ms.use_nodes = True; nt = ms.node_tree
for nd in list(nt.nodes):
    if nd.type != 'OUTPUT_MATERIAL': nt.nodes.remove(nd)
tex = nt.nodes.new('ShaderNodeTexImage'); tex.image = bpy.data.images.load(SCREEN_IMG)
em = nt.nodes.new('ShaderNodeEmission'); em.inputs['Strength'].default_value = 1.1
gl = nt.nodes.new('ShaderNodeBsdfGlossy'); gl.inputs['Roughness'].default_value = 0.06; gl.inputs['Color'].default_value = (1, 1, 1, 1)
fr = nt.nodes.new('ShaderNodeFresnel'); fr.inputs['IOR'].default_value = 1.5
add = nt.nodes.new('ShaderNodeMixShader')
nt.links.new(tex.outputs['Color'], em.inputs['Color']); add.inputs['Fac'].default_value = 0.05
nt.links.new(em.outputs['Emission'], add.inputs[1]); nt.links.new(gl.outputs['BSDF'], add.inputs[2])
nt.links.new(add.outputs['Shader'], nt.nodes['Material Output'].inputs['Surface'])
scr.data.materials.append(ms)
# UV so drehen, dass das Bild aufrecht steht
uv = scr.data.uv_layers.active.data
for poly in scr.data.polygons:
    for li in poly.loop_indices:
        v = scr.data.vertices[scr.data.loops[li].vertex_index].co
        uv[li].uv = ((v.x - (DX - 0.077)) / 0.154, (v.z - (DZ - 0.0432)) / 0.0864)

# Arbeitsplatte: Brett, Obstschale, Wasserkocher
board = box('brett', 0.05, 0.43, -0.13, -0.105, 0.925, 1.21, M_BOARD, 0.012); board.rotation_euler = (0.1, 0, 0)
bpy.ops.mesh.primitive_uv_sphere_add(radius=0.15, location=(0.85, -0.28, 1.04)); bowl = bpy.context.object; bowl.scale = (1, 1, 0.55)
bpy.ops.object.shade_smooth(); bowl.data.materials.append(M_CERAMIC)
bpy.ops.object.mode_set(mode='EDIT'); import bmesh
bm = bmesh.from_edit_mesh(bowl.data)
for v in [v for v in bm.verts if v.co.z > 0.0]: bm.verts.remove(v)
bmesh.update_edit_mesh(bowl.data); bpy.ops.object.mode_set(mode='OBJECT')
sol = bowl.modifiers.new('s', 'SOLIDIFY'); sol.thickness = 0.008
for (fx, fy, col) in [(0.8, -0.3, '#e8862a'), (0.89, -0.25, '#c63a2c'), (0.86, -0.34, '#9cbf3c'), (0.92, -0.33, '#e8a92a')]:
    bpy.ops.mesh.primitive_uv_sphere_add(radius=0.04, location=(fx, fy, 1.02)); bpy.ops.object.shade_smooth()
    bpy.context.object.data.materials.append(mat('obst', srgb(col), 0.4))
bpy.ops.mesh.primitive_cylinder_add(radius=0.08, depth=0.2, location=(2.0, -0.25, 1.02)); k = bpy.context.object; k.data.materials.append(M_STEEL)
bv = k.modifiers.new('b', 'BEVEL'); bv.width = 0.02; bv.segments = 4; bpy.ops.object.shade_smooth()


# Mehr Leben auf der Arbeitsplatte
bpy.ops.mesh.primitive_cylinder_add(radius=0.06, depth=0.16, location=(-0.95, -0.22, 1.0)); c = bpy.context.object; c.data.materials.append(mat('topf', srgb('#d8d2c8'), 0.35))
c.modifiers.new('b', 'BEVEL').width = 0.008
for i, (ox, oy, tilt) in enumerate([(-0.012, 0, 0.12), (0.015, 0.01, -0.15), (0, -0.015, 0.05), (0.01, 0.015, 0.2)]):
    bpy.ops.mesh.primitive_cylinder_add(radius=0.007, depth=0.3, location=(-0.95+ox, -0.22+oy, 1.12), rotation=(tilt, tilt*0.6, 0)); bpy.context.object.data.materials.append(M_BOARD)
    bpy.ops.mesh.primitive_uv_sphere_add(radius=0.022, location=(-0.95+ox+tilt*0.13*0.6, -0.22+oy-tilt*0.13, 1.26)); sp = bpy.context.object; sp.scale = (1, 0.5, 1.4); sp.data.materials.append(M_BOARD)
for i, (h, col) in enumerate([(0.035, '#2f4a6b'), (0.03, '#b5533c'), (0.04, '#d9c9a8')]):
    z0 = 0.92 + sum(x for x, _ in [(0.035, 0), (0.03, 0), (0.04, 0)][:i])
    b = box('buch', 1.35 + i*0.01, 1.62 + i*0.01, -0.5, -0.29, z0, z0 + h, mat('buch', srgb(col), 0.6), 0.003)
    b.rotation_euler = (0, 0, 0.08 * (i - 1))
# Kräutertopf
bpy.ops.mesh.primitive_cylinder_add(radius=0.055, depth=0.1, location=(-0.3, -0.18, 0.97)); bpy.context.object.data.materials.append(mat('terrakotta', srgb('#b86a45'), 0.7))
random.seed(9)
for i in range(70):
    a = random.uniform(0, 2*math.pi); r = random.uniform(0, 0.07)
    bpy.ops.mesh.primitive_uv_sphere_add(radius=1, location=(-0.3+math.cos(a)*r, -0.18+math.sin(a)*r, 1.03+random.uniform(0, 0.1)), rotation=(random.uniform(0,3), random.uniform(0,3), random.uniform(0,3))); bpy.context.object.scale=(0.016,0.009,0.003)
    bpy.context.object.data.materials.append(M_LEAF); bpy.ops.object.shade_smooth()

# Pendelleuchten
for lx in (1.35, 2.15):
    bpy.ops.mesh.primitive_cylinder_add(radius=0.003, depth=0.75, location=(lx, -0.45, 2.7-0.375)); bpy.context.object.data.materials.append(M_LAMP)
    bpy.ops.mesh.primitive_uv_sphere_add(radius=0.17, location=(lx, -0.45, 1.95)); d = bpy.context.object; d.scale = (1, 1, 0.6)
    bpy.ops.object.mode_set(mode='EDIT'); bm = bmesh.from_edit_mesh(d.data)
    for v in [v for v in bm.verts if v.co.z < -0.02]: bm.verts.remove(v)
    bmesh.update_edit_mesh(d.data); bpy.ops.object.mode_set(mode='OBJECT')
    d.modifiers.new('s', 'SOLIDIFY').thickness = 0.004; bpy.ops.object.shade_smooth(); d.data.materials.append(M_LAMP)
    bpy.ops.mesh.primitive_uv_sphere_add(radius=0.04, location=(lx, -0.45, 1.96)); bpy.context.object.data.materials.append(emis('birne', srgb('#fff1d6'), 6))
    bpy.ops.object.light_add(type='POINT', location=(lx, -0.45, 1.93)); L = bpy.context.object.data; L.energy = 18; L.color = srgb('#ffe6c4'); L.shadow_soft_size = 0.04

# Fenster: weißer Rahmen, Sprosse, Glas, Fensterbank, Garten dahinter
M_FRAME = mat('rahmen', srgb('#f4f3f0'), 0.35)
fw = 0.055; fy0, fy1 = 0.16, 0.22
box('rahmen_l', WX0, WX0+fw, fy0, fy1, WZ0+fw+0.0005, WZ1-fw-0.0005, M_FRAME, 0.004)
box('rahmen_r', WX1-fw, WX1, fy0, fy1, WZ0+fw+0.0005, WZ1-fw-0.0005, M_FRAME, 0.004)
box('rahmen_u', WX0, WX1, fy0, fy1, WZ0, WZ0+fw, M_FRAME, 0.004)
box('rahmen_o', WX0, WX1, fy0, fy1, WZ1-fw, WZ1, M_FRAME, 0.004)
box('fluegel_mitte', (WX0+WX1)/2-0.03, (WX0+WX1)/2+0.03, fy0-0.01, fy1-0.003, WZ0+fw+0.0005, WZ1-fw-0.0005, M_FRAME, 0.004)
for gx0, gx1 in ((WX0+fw, (WX0+WX1)/2-0.03), ((WX0+WX1)/2+0.03, WX1-fw)):
    bpy.ops.mesh.primitive_plane_add(size=1, location=((gx0+gx1)/2, 0.19, (WZ0+WZ1)/2), rotation=(math.pi/2, 0, 0))
    g = bpy.context.object; g.scale = (gx1-gx0, WZ1-WZ0-2*fw, 1)
    mg = bpy.data.materials.new('glas'); mg.use_nodes = True; nt = mg.node_tree
    for nd in list(nt.nodes):
        if nd.type != 'OUTPUT_MATERIAL': nt.nodes.remove(nd)
    tr = nt.nodes.new('ShaderNodeBsdfTransparent'); gl = nt.nodes.new('ShaderNodeBsdfGlossy'); gl.inputs['Roughness'].default_value = 0.02
    mx = nt.nodes.new('ShaderNodeMixShader'); mx.inputs['Fac'].default_value = 0.07
    nt.links.new(tr.outputs[0], mx.inputs[1]); nt.links.new(gl.outputs[0], mx.inputs[2]); nt.links.new(mx.outputs[0], nt.nodes['Material Output'].inputs['Surface'])
    g.data.materials.append(mg)
box('fensterbank', WX0-0.03, WX1+0.03, -0.03, 0.17, WZ0-0.03, WZ0+0.002, M_FRAME, 0.003)
# kleine Pflanze auf der Fensterbank
bpy.ops.mesh.primitive_cylinder_add(radius=0.045, depth=0.09, location=(0.38, 0.06, WZ0+0.045)); bpy.context.object.data.materials.append(M_CERAMIC)
random.seed(21)
for i in range(40):
    a = random.uniform(0, 2*math.pi); r = random.uniform(0, 0.05)
    bpy.ops.mesh.primitive_uv_sphere_add(radius=1, location=(0.38+math.cos(a)*r, 0.06+math.sin(a)*r, WZ0+0.1+random.uniform(0, 0.09)), rotation=(random.uniform(0,3), random.uniform(0,3), random.uniform(0,3)))
    bpy.context.object.scale = (0.02, 0.012, 0.004); bpy.context.object.data.materials.append(M_LEAF); bpy.ops.object.shade_smooth()
# Garten: leuchtende Kulisse mit Himmel, Hecke und Bäumen (durch die Schärfentiefe weich)
bpy.ops.mesh.primitive_plane_add(size=1, location=(0.2, 3.5, 1.6), rotation=(math.pi/2, 0, 0))
bg = bpy.context.object; bg.scale = (9, 6, 1)
mb = bpy.data.materials.new('garten'); mb.use_nodes = True; nt = mb.node_tree
for nd in list(nt.nodes):
    if nd.type != 'OUTPUT_MATERIAL': nt.nodes.remove(nd)
n = nt.nodes; l = nt.links
tc = n.new('ShaderNodeTexCoord'); sep = n.new('ShaderNodeSeparateXYZ'); l.new(tc.outputs['Generated'], sep.inputs[0])
sky = n.new('ShaderNodeValToRGB'); sky.color_ramp.elements[0].position = 0.45; sky.color_ramp.elements[0].color = (*srgb('#dfe9f2'), 1)
sky.color_ramp.elements[1].position = 0.9; sky.color_ramp.elements[1].color = (*srgb('#9fbfdc'), 1); l.new(sep.outputs['Y'], sky.inputs[0])
noi = n.new('ShaderNodeTexNoise'); noi.inputs['Scale'].default_value = 9; noi.inputs['Detail'].default_value = 10; noi.inputs['Roughness'].default_value = 0.65
l.new(tc.outputs['Generated'], noi.inputs['Vector'])
hgt = n.new('ShaderNodeMath'); hgt.operation = 'MULTIPLY_ADD'; hgt.inputs[1].default_value = 0.3; hgt.inputs[2].default_value = 0.42
l.new(noi.outputs['Fac'], hgt.inputs[0])
msk = n.new('ShaderNodeMath'); msk.operation = 'LESS_THAN'; l.new(sep.outputs['Y'], msk.inputs[0]); l.new(hgt.outputs[0], msk.inputs[1])
leaf = n.new('ShaderNodeValToRGB'); leaf.color_ramp.elements[0].color = (*srgb('#3d5b2e'), 1); leaf.color_ramp.elements[1].color = (*srgb('#8fae5a'), 1)
l.new(noi.outputs['Fac'], leaf.inputs[0])
mix = n.new('ShaderNodeMix'); mix.data_type = 'RGBA'; l.new(msk.outputs[0], mix.inputs['Factor']); l.new(sky.outputs['Color'], mix.inputs['A']); l.new(leaf.outputs['Color'], mix.inputs['B'])
em = n.new('ShaderNodeEmission'); em.inputs['Strength'].default_value = 1.15
l.new(mix.outputs['Result'], em.inputs['Color']); l.new(em.outputs[0], n['Material Output'].inputs['Surface'])
bg.data.materials.append(mb)
# Tageslicht durchs Fenster
bpy.ops.object.light_add(type='AREA', location=((WX0+WX1)/2, 0.45, (WZ0+WZ1)/2+0.1), rotation=(math.radians(-100), 0, 0))
FL = bpy.context.object; FL.visible_camera = False; FL.visible_glossy = False
FL.data.shape = 'RECTANGLE'; FL.data.size = WX1-WX0; FL.data.size_y = WZ1-WZ0; FL.data.energy = 220; FL.data.color = srgb('#eef3ff')

# Licht: Fenster rechts (Flächenlicht) + Raumlicht
bpy.ops.object.light_add(type='AREA', location=(3.4, -1.6, 1.7), rotation=(0, math.radians(-90), 0)); A = bpy.context.object.data
A.shape = 'RECTANGLE'; A.size = 1.6; A.size_y = 1.3; A.energy = 900; A.color = srgb('#e8f0ff')
bpy.ops.object.light_add(type='AREA', location=(-0.3, -3.5, 2.6), rotation=(math.radians(60), 0, 0)); A2 = bpy.context.object.data
A2.size = 3; A2.energy = 260; A2.color = srgb('#fff4e6')
world = bpy.data.worlds.new('w'); sc.world = world; world.use_nodes = True
world.node_tree.nodes['Background'].inputs['Color'].default_value = (*srgb('#cdd6e0'), 1); world.node_tree.nodes['Background'].inputs['Strength'].default_value = 0.35

# Kamera
# Display von Beginn an im Bildmittelpunkt-Bereich und scharf (Schärfe auf dem Display)
CAMS = {'A': ((-0.47, -1.35, 1.5), (-0.44, 0, 1.44), 1.35), 'B': ((-0.53, -0.95, 1.6), (-0.54, 0, 1.53), 0.92), 'C': ((-0.55, -0.62, 1.575), (-0.55, 0, 1.556), 0.58)}
loc, tgt, fd = CAMS[SHOT]
bpy.ops.object.camera_add(location=loc)
cam = bpy.context.object; sc.camera = cam
target = Vector(tgt); cam.rotation_euler = (target - cam.location).to_track_quat('-Z', 'Y').to_euler()
cam.data.lens = 40
cam.data.dof.use_dof = True; cam.data.dof.focus_distance = fd; cam.data.dof.aperture_fstop = 3.2

sc.render.engine = 'CYCLES'; sc.cycles.device = 'CPU'; sc.cycles.samples = SAMPLES; sc.cycles.use_denoising = True
sc.render.resolution_x, sc.render.resolution_y = RES; sc.render.resolution_percentage = 100
sc.view_settings.view_transform = 'AgX'; sc.view_settings.look = 'AgX - Medium High Contrast'; sc.view_settings.exposure = -0.35
sc.render.filepath = f'/tmp/k3d/render-{SHOT}.png'; sc.render.image_settings.file_format = 'PNG'
sc.cycles.max_bounces = 6

# Bildschirm-Ecken im Bild
dg = bpy.context.evaluated_depsgraph_get()
pts = []
for (sx, sz) in [(-0.077, 0.0432), (0.077, 0.0432), (0.077, -0.0432), (-0.077, -0.0432)]:
    p = world_to_camera_view(sc, cam, Vector((DX+sx, -0.0365, DZ+sz)))
    pts.append((p.x * RES[0], (1 - p.y) * RES[1]))
json.dump(pts, open(f'/tmp/k3d/screen-{SHOT}.json', 'w'))
print('ECKEN', pts)
bpy.ops.render.render(write_still=True)
