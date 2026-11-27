/**
 * TSF 原生帧编解码：8 字节定长头 + JSON 载荷。
 *
 * 字节布局（唯一权威：`tsf/src/Protocol/Frame/HeaderFrame.php`）：
 * ```
 * | len(4B 大端, 含 8B 头) | msgId(2B 大端) | flags(1B) | reserved(1B) | body |
 * ```
 *
 * 为什么不用 `{type, data}` 文本信封：服务端是 TSF 原生传输（二进制帧 +
 * `payload=json`），解包在框架内部完成，业务只按 msgId 分发。客户端跟着走同一套，
 * 省掉一次字符串 switch，也避免两侧帧格式各写一份。
 *
 * 注意：
 * - WS 用**二进制**收发（`socket.binaryType = "arraybuffer"`），文本帧服务端不认；
 * - 一条 WS 消息装一帧即可（服务端 `feed()` 支持多帧粘包，但没必要）；
 * - 顶层载荷必须是 object/array —— 服务端 `JsonPayload::unpack` 拒绝标量。
 */

/** 头部长度（含在 len 里） */
export const FRAME_HEADER_SIZE = 8;

/** 编码一帧 */
export function encodeFrame(msgId: number, data?: unknown): ArrayBuffer {
  const body = new TextEncoder().encode(JSON.stringify(data ?? {}));
  const len = FRAME_HEADER_SIZE + body.length;
  const buf = new Uint8Array(len);
  const view = new DataView(buf.buffer);
  view.setUint32(0, len, false);
  view.setUint16(4, msgId & 0xffff, false);
  view.setUint8(6, 0);
  view.setUint8(7, 0);
  buf.set(body, FRAME_HEADER_SIZE);
  return buf.buffer;
}

/** 解码一帧；数据不完整或长度非法返回 null（调用方直接丢弃） */
export function decodeFrame(raw: ArrayBuffer): { msgId: number; data: Record<string, unknown> } | null {
  if (raw.byteLength < FRAME_HEADER_SIZE) return null;
  const view = new DataView(raw);
  const len = view.getUint32(0, false);
  if (len < FRAME_HEADER_SIZE || raw.byteLength < len) return null;

  const msgId = view.getUint16(4, false);
  const bodyBytes = new Uint8Array(raw, FRAME_HEADER_SIZE, len - FRAME_HEADER_SIZE);
  let data: Record<string, unknown> = {};
  if (bodyBytes.length > 0) {
    const text = new TextDecoder().decode(bodyBytes);
    try {
      const parsed = JSON.parse(text);
      data = parsed === null || typeof parsed !== "object" ? {} : (parsed as Record<string, unknown>);
    } catch {
      return null;
    }
  }
  return { msgId, data };
}
