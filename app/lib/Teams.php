<?php
/**
 * IDDMask v2.2.0 — equipas
 *
 * Uma equipa tem um dono (quem a criou) e membros com papel (leitor, editor, gestor).
 * O papel na equipa aplica-se a todos os projetos da equipa. Os projetos da equipa
 * pertencem ao dono da equipa. Apagar a equipa devolve os projetos ao dono.
 * Quem não pertence à equipa recebe o mesmo erro que para uma equipa inexistente.
 */
declare(strict_types=1);

namespace IDDMask;

defined('IDDMASK') || exit;

final class Teams
{
    private Workspace $ws;
    private Db $db;
    private int $me;

    public function __construct(Workspace $ws)
    {
        $this->ws = $ws;
        $this->db = $ws->app()->db;
        $this->me = $ws->userId;
    }

    /** Equipas de que sou dono ou membro ('role', 'members', 'projects', 'owner_name'). */
    public function list(): array
    {
        $rows = $this->db->all(
            'SELECT t.id, t.name, t.owner_id, t.created_at, u.name AS owner_name, tm.role AS member_role,
                    (SELECT COUNT(*) FROM team_members x WHERE x.team_id = t.id) + 1 AS members,
                    (SELECT COUNT(*) FROM projects p WHERE p.team_id = t.id AND p.archived_at IS NULL) AS projects
             FROM teams t JOIN users u ON u.id = t.owner_id
             LEFT JOIN team_members tm ON tm.team_id = t.id AND tm.user_id = ?
             WHERE t.owner_id = ? OR tm.user_id IS NOT NULL
             ORDER BY t.name',
            [$this->me, $this->me]
        );
        foreach ($rows as &$r) {
            $r['role'] = (int) $r['owner_id'] === $this->me ? 'dono' : $r['member_role'];
        }
        return $rows;
    }

    /** Equipas onde posso criar projetos (dono ou gestor). */
    public function creatable(): array
    {
        return array_values(array_filter($this->list(), static fn($t) => Workspace::can($t['role'], 'gestor')));
    }

    public function team(int $teamId, string $need = 'leitor'): array
    {
        $t = $this->db->one(
            'SELECT t.*, u.name AS owner_name, u.email AS owner_email, tm.role AS member_role
             FROM teams t JOIN users u ON u.id = t.owner_id
             LEFT JOIN team_members tm ON tm.team_id = t.id AND tm.user_id = ?
             WHERE t.id = ? AND (t.owner_id = ? OR tm.user_id IS NOT NULL)',
            [$this->me, $teamId, $this->me]
        );
        if (!$t) {
            throw new NotFound('Equipa');
        }
        $t['role'] = (int) $t['owner_id'] === $this->me ? 'dono' : $t['member_role'];
        if (!Workspace::can($t['role'], $need)) {
            throw new UserError('O seu papel nesta equipa (' . Workspace::ROLE_LABELS[$t['role']] . ') não permite esta ação.');
        }
        return $t;
    }

    public function create(string $name): int
    {
        $name = trim($name);
        if ($name === '') {
            throw new UserError('Indique o nome da equipa.');
        }
        $id = $this->db->insert('INSERT INTO teams (owner_id, name) VALUES (?, ?)', [$this->me, mb_substr($name, 0, 190)]);
        $this->ws->app()->audit($this->me, null, 'team_created', ['team_id' => $id]);
        return $id;
    }

    public function rename(int $teamId, string $name): void
    {
        $this->team($teamId, 'gestor');
        $name = trim($name);
        if ($name === '') {
            throw new UserError('Indique o nome da equipa.');
        }
        $this->db->run('UPDATE teams SET name = ? WHERE id = ?', [mb_substr($name, 0, 190), $teamId]);
    }

    /** Só o dono. Os projetos da equipa voltam a ser projetos pessoais do dono. */
    public function delete(int $teamId): void
    {
        $this->team($teamId, 'dono');
        $this->db->tx(function (Db $db) use ($teamId) {
            $db->run('UPDATE projects SET team_id = NULL WHERE team_id = ?', [$teamId]);
            $db->run('DELETE FROM teams WHERE id = ?', [$teamId]);
        });
        $this->ws->app()->audit($this->me, null, 'team_deleted', ['team_id' => $teamId]);
    }

    /** Dono primeiro, depois membros por papel. */
    public function members(int $teamId): array
    {
        $t = $this->team($teamId);
        $out = [['id' => (int) $t['owner_id'], 'name' => $t['owner_name'], 'email' => $t['owner_email'], 'role' => 'dono']];
        foreach ($this->db->all(
            "SELECT u.id, u.name, u.email, tm.role FROM team_members tm JOIN users u ON u.id = tm.user_id
             WHERE tm.team_id = ? ORDER BY FIELD(tm.role, 'gestor', 'editor', 'leitor'), u.name",
            [$teamId]
        ) as $m) {
            $m['id'] = (int) $m['id'];
            $out[] = $m;
        }
        return $out;
    }

    /** Acrescenta ou muda o papel de um membro. Dono ou gestor; só o dono nomeia gestores. */
    public function setMember(int $teamId, string $email, string $role): void
    {
        $t = $this->team($teamId, 'gestor');
        if (!in_array($role, ['leitor', 'editor', 'gestor'], true)) {
            throw new UserError('Papel inválido.');
        }
        if ($role === 'gestor' && $t['role'] !== 'dono') {
            throw new UserError('Só o dono da equipa pode nomear gestores.');
        }
        $u = $this->db->one('SELECT id, active FROM users WHERE email = ?', [mb_strtolower(trim($email))]);
        if (!$u || !(int) $u['active']) {
            throw new UserError('Não existe nenhuma conta ativa com esse email.');
        }
        if ((int) $u['id'] === (int) $t['owner_id']) {
            throw new UserError('Essa conta é a dona da equipa.');
        }
        $cur = $this->db->value('SELECT role FROM team_members WHERE team_id = ? AND user_id = ?', [$teamId, (int) $u['id']]);
        if ($cur === 'gestor' && $t['role'] !== 'dono') {
            throw new UserError('Só o dono da equipa pode mudar o papel de um gestor.');
        }
        $this->db->run(
            'INSERT INTO team_members (team_id, user_id, role) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE role = VALUES(role)',
            [$teamId, (int) $u['id'], $role]
        );
        $this->ws->app()->audit($this->me, null, 'team_member_set', ['team_id' => $teamId, 'user_id' => (int) $u['id'], 'role' => $role]);
    }

    /** Retira um membro (dono ou gestor; um gestor só pelo dono) ou sai da equipa (o próprio). */
    public function removeMember(int $teamId, int $userId): void
    {
        if ($userId === $this->me) {
            $t = $this->team($teamId);
            if ($t['role'] === 'dono') {
                throw new UserError('O dono não pode sair da equipa. Pode apagá-la.');
            }
        } else {
            $t = $this->team($teamId, 'gestor');
            $cur = $this->db->value('SELECT role FROM team_members WHERE team_id = ? AND user_id = ?', [$teamId, $userId]);
            if ($cur === 'gestor' && $t['role'] !== 'dono') {
                throw new UserError('Só o dono da equipa pode retirar um gestor.');
            }
        }
        $this->db->run('DELETE FROM team_members WHERE team_id = ? AND user_id = ?', [$teamId, $userId]);
        $this->ws->app()->audit($this->me, null, 'team_member_removed', ['team_id' => $teamId, 'user_id' => $userId]);
    }

    /** Projetos da equipa a que tenho acesso (todos, se sou membro). */
    public function projects(int $teamId): array
    {
        $this->team($teamId);
        return array_values(array_filter($this->ws->projects(), static fn($p) => (int) $p['team_id'] === $teamId));
    }
}
