<?php

namespace Shared\Protocol;

/**
 * 进程内消息号（handler → Service 的转发用）。
 *
 * 与 `MsgId` 分开是刻意的：`MsgId` 是**线上协议**，改一个数字客户端就得跟着改；
 * 这里只是进程内的投递编号，调整它不影响任何客户端。
 *
 * 号段从 9000 起，和 `MsgId` 的 1xxx~6xxx 不重叠 —— 万一有人把内部消息发到网络上，
 * 对端也认不出来，不会误当成业务消息。
 */
final class SvcCmd
{
    /** 100ms 世界节拍（Service 自己的定时器消息） */
    public const TICK = 9001;

    /** 进图：{fd, uid, mapId} */
    public const JOIN = 9002;

    /** 位置上报：{fd, mapId, x, y, moving} */
    public const MOVE = 9003;

    /** 出手：{fd, uid, cast} */
    public const CAST = 9004;

    /** 拾取：{fd, uid, dropId} */
    public const PICK = 9005;

    /** 断线：{fd} */
    public const DISCONNECT = 9006;
}
