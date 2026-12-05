import math
from pathlib import Path

import cv2
import numpy as np
from PIL import Image


SCALE = 2.25


def draw_target(start, rect, ellipse=False):
    x, y, w, h = rect
    cx, cy = x+w/2, y+h/2
    dx, dy = start[0]-cx, start[1]-cy
    if ellipse:
        factor = 1/math.hypot(dx/(w/2),dy/(h/2))
    else:
        factor = 1/max(abs(dx/(w/2)),abs(dy/(h/2)))
    return cx+dx*factor, cy+dy*factor


def golden_components(rgb):
    hsv = cv2.cvtColor(rgb,cv2.COLOR_RGB2HSV)
    candidate = cv2.inRange(hsv,(16,125,175),(37,255,255))
    rgb_match = (rgb[:,:,0].astype('int16')-rgb[:,:,1]>8)&(rgb[:,:,1].astype('int16')-rgb[:,:,2]>96)
    candidate &= rgb_match.astype('uint8')*255
    mask = cv2.morphologyEx(candidate,cv2.MORPH_CLOSE,np.ones((3,3),np.uint8))
    count, _, stats, _ = cv2.connectedComponentsWithStats(mask)
    found = []
    for x,y,w,h,size in stats[1:count]:
        if w<8 or h<5 or size<14 or size/(w*h)>.83 or w/h>30 or h/w>18:
            continue
        if size<.38*(w+h):
            continue
        row=mask[y:y+h,x:x+w]
        v=max(1,int(h*.14)); u=max(1,int(w*.14))
        rectangle = ((row[:v,u:w-u]>0).mean()>.25 and (row[-v:,u:w-u]>0).mean()>.25
                     and ((row[v:h-v,:u]>0).mean()>.11 or (row[v:h-v,-u:]>0).mean()>.11))
        found.append(((int(x),int(y),int(w),int(h)),not rectangle))
    return found


def tile_layout(height, count):
    slot=(height-30)/count
    tile_h=min(slot-13,156 if count==1 else 118)
    for index in range(count):
        top=15+index*slot+(slot-13-tile_h)/2
        yield top,tile_h,(493,top+(tile_h-17)/2)


def p(n):
    return round(n*SCALE)


def find_tiles(rgb):
    ref=np.asarray((233,244,238),dtype='int16')
    at_edge=rgb[:,p(495):p(500)].astype('int16')
    rows=(np.abs(at_edge-ref).max(axis=2)<8).sum(axis=1)>3
    jumps=np.where(np.diff(np.pad(rows.astype('uint8'),(1,1)))!=0)[0]
    return [(a,b) for a,b in zip(jumps[::2],jumps[1::2]) if b-a>p(45)]


def choose_targets(rgb, tiles, rects):
    results=[]
    grayscale=cv2.cvtColor(rgb,cv2.COLOR_RGB2GRAY)
    for _,_,anchor in tiles:
        start=tuple(p(x) for x in anchor)
        options=[]
        for rect,ellipse in rects:
            for curved in (False,True):
                hit=draw_target(start,rect,curved)
                x,y=np.array([(start[0]+t*(hit[0]-start[0]),start[1]+t*(hit[1]-start[1])) for t in np.linspace(.12,.91,32)]).T
                low=np.array([grayscale[np.clip(y.astype('int32')+dy,0,grayscale.shape[0]-1),np.clip(x.astype('int32'),0,grayscale.shape[1]-1)] for dy in (-2,-1,0,1,2)]).min(axis=0)
                score=(low<66).mean()
                options.append((float(score),rect,ellipse,curved))
        options.sort(key=lambda opt:(opt[0], opt[2]==opt[3]),reverse=True)
        high=next((v for v in options if not any(v[1]==r[1] for r in results)),None)
        if high:
            results.append(high)
    return results


def extract_staff_panel(image):
    rgb = np.array(image.convert('RGB'))
    height=round(rgb.shape[0]/SCALE)
    count=len(find_tiles(rgb))
    assert count in (1,2), f'{count} tiles for {image.size}'
    tiles=list(tile_layout(height,count))
    left=rgb[:,:p(482)].copy()
    rects=golden_components(left)
    attempts=choose_targets(rgb,tiles,rects)
    return rgb,height,tiles,left,rects,attempts


def collect_panel_image(whole, left, tiles, targets):
    mask=np.zeros(left.shape[:2],dtype=np.uint8)
    for (_,_,anchor),(_,rect,ellipse,actual_hit_circle) in zip(tiles,targets,strict=True):
        start=tuple(p(k) for k in anchor)
        x,y,w,h=rect
        hit=tuple(round(v) for v in draw_target(start,rect,actual_hit_circle))
        if ellipse:
            cv2.ellipse(mask,(x+w//2,y+h//2),(w//2,h//2),0,0,360,255,12)
        else:
            cv2.rectangle(mask,(x,y),(x+w,y+h),255,12)
        cv2.line(mask,start,hit,255,14,cv2.LINE_8)
        cv2.circle(mask,hit,15,255,-1)
    cleaned=cv2.inpaint(left,mask,4,cv2.INPAINT_TELEA)
    # The source's screenshot rectangle is centered inside a pastel matte.
    x0,x1,y0,y1=p(11),p(471),p(9),left.shape[0]-p(9)
    content=cleaned[y0:y1,x0:x1]
    ref=np.array((243,248,245),dtype='int16')
    contrast=(np.abs(content.astype('int16')-ref).max(axis=2)>8)
    x=np.where(contrast.mean(axis=0)>.14)[0]
    y=np.where(contrast.mean(axis=1)>.14)[0]
    if len(x) and len(y):
        x0,x1=x0+x[0],x0+x[-1]+1
        y0,y1=y0+y[0],y0+y[-1]+1
    return Image.fromarray(cleaned[y0:y1,x0:x1]),(x0,y0,x1,y1),mask


def crop_magnifier(rgb, top, height):
    x0,x1,y0,y1=p(499),p(698),p(top+3),p(top+height-22)
    sample=rgb[y0:y1,x0:x1]
    ref=np.array((233,244,238),dtype='int16')
    different=np.abs(sample.astype('int16')-ref).max(axis=2)>8
    keep_x=np.where(different.mean(axis=0)>.06)[0]
    keep_y=np.where(different.mean(axis=1)>.06)[0]
    if len(keep_x) and len(keep_y):
        x0,x1=x0+keep_x[0],x0+keep_x[-1]+1
        y0,y1=y0+keep_y[0],y0+keep_y[-1]+1
    return Image.fromarray(rgb[y0:y1,x0:x1]),(x0,y0,x1,y1)


def local_image(folder, media_id):
    options=list(Path(folder).glob(f'{media_id}.*'))
    if len(options)!=1:
        return None
    return Image.open(options[0]).copy()
