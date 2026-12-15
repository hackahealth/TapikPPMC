<?php
declare(strict_types=1);

namespace App\Core;

/** Minimal right-to-left Word (.docx) writer: headings, paragraphs and tables. */
final class Docx
{
    private array $body = [];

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
        $z->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/><Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/><Override PartName="/word/footer1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/></Types>');
        $z->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $z->addFromString('word/_rels/document.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer" Target="footer1.xml"/></Relationships>');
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
