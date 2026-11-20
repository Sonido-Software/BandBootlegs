import { describe, it, expect } from 'vitest';
import { Muxer, ArrayBufferTarget } from 'webm-muxer';
import { parseHead, parseCues, parseClusterPackets } from '@/lib/multitrackPlayer.js';

// OpusHead for mono 48 kHz with the 312-sample pre-skip Chrome's encoder writes.
const OPUS_HEAD = new Uint8Array([0x4f, 0x70, 0x75, 0x73, 0x48, 0x65, 0x61, 0x64, 1, 1, 0x38, 0x01, 0x80, 0xbb, 0, 0, 0, 0, 0]);

/**
 * A mono Opus WebM laid out the way opusEncode.js writes uploads (same muxer,
 * same options), from fake 20 ms packets whose bytes encode their index so a
 * test can check every packet comes back intact and in order.
 */
function makeWebm(seconds) {
    const muxer = new Muxer({
        target: new ArrayBufferTarget(),
        audio: { codec: 'A_OPUS', numberOfChannels: 1, sampleRate: 48000 },
        firstTimestampBehavior: 'strict',
    });
    const count = Math.round(seconds / 0.02);
    for (let i = 0; i < count; i++) {
        const data = new Uint8Array(40 + (i % 7)).fill(i % 251);
        data[0] = i & 0xff;
        data[1] = i >> 8;
        muxer.addAudioChunkRaw(data, 'key', i * 20_000, i === 0
            ? { decoderConfig: { codec: 'opus', sampleRate: 48000, numberOfChannels: 1, description: OPUS_HEAD } }
            : undefined);
    }
    muxer.finalize();
    return { bytes: new Uint8Array(muxer.target.buffer), count };
}

function clusterBytes(bytes, head, clusters, i) {
    const end = i + 1 < clusters.length ? clusters[i + 1].pos : head.cuesPos;
    return bytes.subarray(clusters[i].pos, end);
}

describe('multitrackPlayer WebM reading', () => {
    it('finds the Cues, decoder config and duration in the header bytes', () => {
        const { bytes } = makeWebm(5);
        const head = parseHead(bytes.subarray(0, 64 * 1024));

        expect(head.sampleRate).toBe(48000);
        expect(head.channels).toBe(1);
        expect(head.timescale).toBe(1_000_000);
        expect([...head.description]).toEqual([...OPUS_HEAD]);
        expect(head.cuesPos).toBeGreaterThan(head.firstClusterPos);
        expect(head.cuesPos).toBeLessThan(bytes.length);
    });

    it('indexes every cluster, in order, from the Cues', () => {
        const { bytes } = makeWebm(5);
        const head = parseHead(bytes.subarray(0, 64 * 1024));
        const clusters = parseCues(bytes.subarray(head.cuesPos), head.segmentStart, head.timescale);

        expect(clusters[0]).toEqual({ pos: head.firstClusterPos, time: 0 });
        for (let i = 1; i < clusters.length; i++) {
            expect(clusters[i].pos).toBeGreaterThan(clusters[i - 1].pos);
            expect(clusters[i].time).toBeGreaterThan(clusters[i - 1].time);
        }
        expect(clusters.at(-1).time).toBeLessThan(5);
    });

    it('reads back every packet with its timestamp, cluster by cluster', () => {
        const { bytes, count } = makeWebm(5);
        const head = parseHead(bytes.subarray(0, 64 * 1024));
        const clusters = parseCues(bytes.subarray(head.cuesPos), head.segmentStart, head.timescale);

        const packets = clusters.flatMap((_, i) => parseClusterPackets(clusterBytes(bytes, head, clusters, i), head.timescale));

        expect(packets).toHaveLength(count);
        packets.forEach(([micros, data], i) => {
            expect(micros).toBe(i * 20_000);
            expect(data[0] | (data[1] << 8)).toBe(i);
            expect(data).toHaveLength(40 + (i % 7));
        });
        // Each cluster's first packet sits at the cluster's Cues time.
        clusters.forEach((c, i) => {
            const [[first]] = parseClusterPackets(clusterBytes(bytes, head, clusters, i), head.timescale);
            expect(first / 1e6).toBeCloseTo(c.time, 3);
        });
    });

    it('rejects a file without a Cues index', () => {
        const { bytes } = makeWebm(1);
        const head = parseHead(bytes.subarray(0, 64 * 1024));
        // Cut the header off after the clusters start, so the SeekHead's Cues
        // entry is the only route to the index; blank its ID so it's gone.
        const copy = bytes.slice(0, head.firstClusterPos);
        const seekId = [0x1c, 0x53, 0xbb, 0x6b];
        for (let p = 0; p < copy.length - 4; p++) {
            if (seekId.every((v, k) => copy[p + k] === v)) copy.set([0, 0, 0, 0], p);
        }
        expect(() => parseHead(copy)).toThrow(/Cues/);
    });
});
