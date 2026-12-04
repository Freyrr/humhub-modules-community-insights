"""Draws resources/module_image.png (256 x 256), in the style of the other
modules of the author: white flat icon on blue, one red accent.

Usage, from the module root (Pillow needed):
    python tests/bin/make-module-image.py
"""
from pathlib import Path

from PIL import Image, ImageDraw

SIZE = 256
SCALE = 4  # drawn larger and reduced, for smooth edges
BLUE = (32, 94, 166)
WHITE = (255, 255, 255)
RED = (232, 93, 93)
OUT = Path(__file__).resolve().parents[2] / 'resources' / 'module_image.png'


def s(*values):
    return [v * SCALE for v in values]


img = Image.new('RGB', (SIZE * SCALE, SIZE * SCALE), BLUE)
d = ImageDraw.Draw(img)

# Axis.
d.rounded_rectangle(s(52, 196, 204, 206), radius=5 * SCALE, fill=WHITE)

# Columns growing to the right, rounded at the top.
for x, top in ((62, 150), (98, 124), (134, 136), (170, 96)):
    d.rounded_rectangle(s(x, top, x + 26, 192), radius=6 * SCALE, fill=WHITE)

# Trend line with a point on the last value.
points = [(56, 120), (100, 88), (140, 102), (190, 56)]
d.line([tuple(s(x, y)) for x, y in points], fill=RED, width=10 * SCALE, joint='curve')
for x, y in points[:-1]:
    d.ellipse(s(x - 5, y - 5, x + 5, y + 5), fill=RED)
d.ellipse(s(190 - 16, 56 - 16, 190 + 16, 56 + 16), fill=WHITE)
d.ellipse(s(190 - 11, 56 - 11, 190 + 11, 56 + 11), fill=RED)

img.resize((SIZE, SIZE), Image.LANCZOS).save(OUT, optimize=True)
print(OUT)
