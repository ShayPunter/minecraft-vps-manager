import { gzipSync } from 'node:zlib';

/** A .tar.gz of plain files (ustar headers), built by hand so the specs need no package. */
export function tarGz(entries: Record<string, string>): Buffer {
    const blocks: Buffer[] = [];

    for (const [name, text] of Object.entries(entries)) {
        const data = Buffer.from(text, 'utf8');
        const header = Buffer.alloc(512);
        header.write(name, 0, 100, 'utf8');
        header.write('0000644\0', 100);
        header.write('0001750\0', 108);
        header.write('0001750\0', 116);
        header.write(data.length.toString(8).padStart(11, '0') + '\0', 124);
        header.write((1764000000).toString(8).padStart(11, '0') + '\0', 136);
        header.write('        ', 148);
        header.write('0', 156);
        header.write('ustar\0' + '00', 257);
        let sum = 0;

        for (const byte of header) {
            sum += byte;
        }

        header.write(sum.toString(8).padStart(6, '0') + '\0 ', 148);
        blocks.push(
            header,
            data,
            Buffer.alloc((512 - (data.length % 512)) % 512),
        );
    }

    blocks.push(Buffer.alloc(1024));

    return gzipSync(Buffer.concat(blocks));
}
