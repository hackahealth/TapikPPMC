<?php
declare(strict_types=1);

namespace App\Core;

/** Minimal right-to-left Word (.docx) writer: headings, paragraphs and tables. */
final class Docx
{
    private array $body = [];
    private array $images = [];

    public function __construct(private string $font = 'B Nazanin', private string $latinFont = 'Tahoma')
    {
    }

    private static function x(string $s): string
    {
        return htmlspecialchars(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $s), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function run(string $text, bool $bold = false, int $size = 24, string $color = ''): string
    {
        $rpr = '<w:rFonts w:ascii="' . $this->latinFont . '" w:hAnsi="' . $this->latinFont . '" w:cs="' . self::x($this->font) . '"/>'
            . ($bold ? '<w:b/><w:bCs/>' : '') . ($color ? '<w:color w:val="' . $color . '"/>' : '')
            . '<w:sz w:val="' . $size . '"/><w:szCs w:val="' . $size . '"/><w:rtl/>';
        $out = '';
        foreach (explode("\n", $text) as $i => $line) {
            $out .= ($i ? '<w:r><w:br/></w:r>' : '') . '<w:r><w:rPr>' . $rpr . '</w:rPr><w:t xml:space="preserve">' . self::x($line) . '</w:t></w:r>';
        }
        return $out;
    }

    private function p(string $runs, string $align = 'both', int $after = 120, string $style = ''): string
    {
        return '<w:p><w:pPr>' . ($style ? '<w:pStyle w:val="' . $style . '"/>' : '') . '<w:bidi/><w:spacing w:after="' . $after . '" w:line="300" w:lineRule="auto"/><w:jc w:val="' . $align . '"/></w:pPr>' . $runs . '</w:p>';
    }

    public function title(string $text): self
    {
        $this->body[] = $this->p($this->run($text, true, 34, '1F3864'), 'center', 240, 'Title');
        return $this;
    }

    public function heading(string $text, int $level = 1): self
    {
        $this->body[] = $this->p($this->run($text, true, $level === 1 ? 28 : 25, '1F3864'), 'start', 100, 'Heading' . $level);
        return $this;
    }

    public function paragraph(string $text, bool $bold = false, string $align = 'both', int $size = 24): self
    {
        foreach (preg_split("/\n{2,}/", trim($text)) as $para) {
            $this->body[] = $this->p($this->run($para, $bold, $size), $align);
        }
        return $this;
    }

    public function table(array $head, array $rows, array $widths = []): self
    {
        $n = max(count($head), $rows ? max(array_map('count', $rows)) : 0);
        if (!$n) return $this;
        $tw = 9600;
        $w = $widths ?: array_fill(0, $n, (int)($tw / $n));
        $b = '<w:top w:val="single" w:sz="4" w:color="999999"/><w:left w:val="single" w:sz="4" w:color="999999"/><w:bottom w:val="single" w:sz="4" w:color="999999"/><w:right w:val="single" w:sz="4" w:color="999999"/><w:insideH w:val="single" w:sz="4" w:color="999999"/><w:insideV w:val="single" w:sz="4" w:color="999999"/>';
        $x = '<w:tbl><w:tblPr><w:bidiVisual/><w:tblW w:w="' . $tw . '" w:type="dxa"/><w:tblBorders>' . $b . '</w:tblBorders><w:tblCellMar><w:left w:w="80" w:type="dxa"/><w:right w:w="80" w:type="dxa"/></w:tblCellMar></w:tblPr><w:tblGrid>';
        foreach ($w as $cw) $x .= '<w:gridCol w:w="' . $cw . '"/>';
        $x .= '</w:tblGrid>';
        $cell = function (string $t, int $i, bool $h) use ($w) {
            return '<w:tc><w:tcPr><w:tcW w:w="' . ($w[$i] ?? 1000) . '" w:type="dxa"/>' . ($h ? '<w:shd w:val="clear" w:color="auto" w:fill="DCE6F1"/>' : '') . '</w:tcPr>'
                . $this->p($this->run($t, $h, 20), 'center', 0) . '</w:tc>';
        };
        if ($head) {
            $x .= '<w:tr><w:trPr><w:tblHeader/></w:trPr>';
            for ($i = 0; $i < $n; $i++) $x .= $cell((string)($head[$i] ?? ''), $i, true);
            $x .= '</w:tr>';
        }
        foreach ($rows as $r) {
            $r = array_values($r);
            $x .= '<w:tr><w:trPr><w:cantSplit/></w:trPr>';
            for ($i = 0; $i < $n; $i++) $x .= $cell((string)($r[$i] ?? ''), $i, false);
            $x .= '</w:tr>';
        }
        $this->body[] = $x . '</w:tbl>';
        $this->body[] = $this->p('', 'start', 60);
        return $this;
    }

    /** Embed an actual raster image, scaled proportionally to fit the report page. */
    public function image(string $path): bool
    {
        $info=@getimagesize($path);
        if (!$info || !in_array($info['mime']??'',['image/jpeg','image/png','image/webp'],true)) return false;
        $w=(int)$info[0]; $h=(int)$info[1];
        if ($w<1 || $h<1) return false;
        $ext=$info['mime']==='image/png'?'png':'jpg';
        $bytes=null;
        if (function_exists('imagecreatefromstring') && $w*$h<=40000000 && ($info['mime']==='image/webp' || max($w,$h)>1600)) {
            $raw=@file_get_contents($path);
            $im=$raw===false?false:@imagecreatefromstring($raw);
            if ($im) {
                $ratio=min(1,1600/max($w,$h));
                $nw=max(1,(int)round($w*$ratio)); $nh=max(1,(int)round($h*$ratio));
                $dst=imagecreatetruecolor($nw,$nh);
                if ($dst) {
                    imagefill($dst,0,0,imagecolorallocate($dst,255,255,255));
                    imagecopyresampled($dst,$im,0,0,0,0,$nw,$nh,$w,$h);
                    ob_start(); imagejpeg($dst,null,88); $bytes=ob_get_clean();
                    imagedestroy($dst); $ext='jpg';
                }
                imagedestroy($im);
            }
        }
        if ($bytes===null || $bytes===false || $bytes==='') {
            if ($info['mime']==='image/webp') return false;
            $bytes=@file_get_contents($path);
            if ($bytes===false || $bytes==='') return false;
        }
        $i=count($this->images)+1;
        $file='image'.$i.'.'.$ext; $rel='rIdImage'.$i;
        $this->images[]=['file'=>$file,'rel'=>$rel,'bytes'=>$bytes];
        $k=min(5400000/$w,4100000/$h);
        $cx=(int)round($w*$k); $cy=(int)round($h*$k);
        $drawing='<w:r><w:drawing><wp:inline xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" distT="0" distB="0" distL="0" distR="0"><wp:extent cx="'.$cx.'" cy="'.$cy.'"/><wp:docPr id="'.$i.'" name="Photo '.$i.'"/><a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:nvPicPr><pic:cNvPr id="'.$i.'" name="'.$file.'"/><pic:cNvPicPr/></pic:nvPicPr><pic:blipFill><a:blip r:embed="'.$rel.'"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill><pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="'.$cx.'" cy="'.$cy.'"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr></pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>';
        $this->body[]=$this->p($drawing,'center',60);
        return true;
    }

    public function pageBreak(): self
    {
        $this->body[] = '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';
        return $this;
    }

    public function build(string $footer = ''): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'docx');
        $z = new \ZipArchive();
        $z->open($tmp, \ZipArchive::OVERWRITE);
        $ns = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
        $z->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Default Extension="jpg" ContentType="image/jpeg"/><Default Extension="png" ContentType="image/png"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/><Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/><Override PartName="/word/footer1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/></Types>');
        $z->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $imageRels='';
        foreach ($this->images as $im) {
            $z->addFromString('word/media/'.$im['file'],$im['bytes']);
            $imageRels.='<Relationship Id="'.$im['rel'].'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/'.$im['file'].'"/>';
        }
        $z->addFromString('word/_rels/document.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer" Target="footer1.xml"/>' . $imageRels . '</Relationships>');
        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:styles ' . $ns . '><w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="' . $this->latinFont . '" w:hAnsi="' . $this->latinFont . '" w:cs="' . self::x($this->font) . '"/><w:sz w:val="24"/><w:szCs w:val="24"/><w:lang w:val="en-US" w:bidi="fa-IR"/></w:rPr></w:rPrDefault><w:pPrDefault><w:pPr><w:bidi/></w:pPr></w:pPrDefault></w:docDefaults>'
            . '<w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/><w:pPr><w:bidi/></w:pPr></w:style>'
            . '<w:style w:type="paragraph" w:styleId="Title"><w:name w:val="Title"/><w:basedOn w:val="Normal"/><w:pPr><w:outlineLvl w:val="0"/></w:pPr></w:style>'
            . '<w:style w:type="paragraph" w:styleId="Heading1"><w:name w:val="heading 1"/><w:basedOn w:val="Normal"/><w:pPr><w:keepNext/><w:spacing w:before="240"/><w:outlineLvl w:val="0"/></w:pPr></w:style>'
            . '<w:style w:type="paragraph" w:styleId="Heading2"><w:name w:val="heading 2"/><w:basedOn w:val="Normal"/><w:pPr><w:keepNext/><w:spacing w:before="160"/><w:outlineLvl w:val="1"/></w:pPr></w:style></w:styles>';
        $z->addFromString('word/styles.xml', $styles);
        $z->addFromString('word/footer1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:ftr ' . $ns . '>' . $this->p($this->run($footer, false, 16, '777777'), 'center', 0)
            . '<w:p><w:pPr><w:jc w:val="center"/></w:pPr><w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText xml:space="preserve"> PAGE </w:instrText></w:r><w:r><w:fldChar w:fldCharType="separate"/></w:r><w:r><w:t>1</w:t></w:r><w:r><w:fldChar w:fldCharType="end"/></w:r></w:p></w:ftr>');
        $z->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document ' . $ns . '><w:body>' . implode('', $this->body)
            . '<w:sectPr><w:footerReference w:type="default" r:id="rId2"/><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1134" w:right="1134" w:bottom="1134" w:left="1134" w:header="567" w:footer="567" w:gutter="0"/><w:bidi/></w:sectPr></w:body></w:document>');
        $z->close();
        $bytes = (string)file_get_contents($tmp);
        @unlink($tmp);
        return $bytes;
    }
}
