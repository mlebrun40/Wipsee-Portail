<?php
// ============================================================
//  Client Synology DSM API
//  Utilisé pour créer / modifier / supprimer des comptes DSM
//  (LDAP brut ne fonctionne pas pour l'écriture sur Synology)
// ============================================================
class SynologyDsmApi
{
    private string $sid  = '';
    private string $base = '';

    public function __construct(string $url)
    {
        $this->base = rtrim($url, '/') . '/webapi';
    }

    // ── Auth ──────────────────────────────────────────────────

    public function login(string $user, string $pass): void
    {
        $r = $this->call('auth.cgi', [
            'api'     => 'SYNO.API.Auth',
            'version' => '7',
            'method'  => 'login',
            'account' => $user,
            'passwd'  => $pass,
            'session' => 'PortailWipsee',
            'format'  => 'sid',
        ]);

        if (!($r['success'] ?? false)) {
            $code = (int)($r['error']['code'] ?? 0);
            throw new RuntimeException(match($code) {
                400     => 'Compte admin DSM invalide',
                401     => 'Compte admin désactivé',
                403     => '2FA requis sur le compte DSM admin',
                404     => 'IP bannie temporairement par DSM',
                default => "Login DSM échoué (code $code) — vérifiez DSM_USER/DSM_PASS dans config.php",
            });
        }

        $this->sid = $r['data']['sid'];
    }

    public function logout(): void
    {
        if (!$this->sid) return;
        try {
            $this->call('auth.cgi', [
                'api'     => 'SYNO.API.Auth',
                'version' => '1',
                'method'  => 'logout',
                'session' => 'PortailWipsee',
            ]);
        } catch (Exception) {}
        $this->sid = '';
    }

    // ── Utilisateurs ──────────────────────────────────────────

    public function createUser(
        string $name,
        string $password,
        string $fullName   = '',
        string $email      = '',
        string $description= '',
        string $expire     = 'never'   // 'never' ou date YYYY-MM-DD
    ): void {
        $r = $this->call('entry.cgi', [
            'api'              => 'SYNO.Core.User',
            'version'          => '1',
            'method'           => 'create',
            'name'             => $name,
            'password'         => $password,
            'email'            => $email,
            'description'      => $description ?: $fullName,
            'expire'           => $expire,
            'cannot_chg_passwd'=> 'false',
            'pwdchange_forced' => 'false',
            'notify_by_email'  => 'false',
            'send_notify'      => 'false',
        ]);

        if (!($r['success'] ?? false)) {
            $code = (int)($r['error']['code'] ?? 0);
            throw new RuntimeException(match($code) {
                40001   => "L'identifiant « $name » est déjà utilisé",
                40002   => 'Mot de passe trop court ou non conforme à la politique DSM',
                40003   => 'Mot de passe invalide',
                default => "Création échouée (code DSM $code)",
            });
        }
    }

    public function modifyUser(string $name, array $params): void
    {
        $params['api']     = 'SYNO.Core.User';
        $params['version'] = '1';
        $params['method']  = 'set';
        $params['name']    = $name;

        $r = $this->call('entry.cgi', $params);

        if (!($r['success'] ?? false)) {
            $code = (int)($r['error']['code'] ?? 0);
            throw new RuntimeException(match($code) {
                40002, 40003 => 'Mot de passe non conforme à la politique DSM',
                default      => "Modification échouée (code DSM $code)",
            });
        }
    }

    /** Active un compte (aucune expiration) */
    public function enableUser(string $name): void
    {
        $this->modifyUser($name, ['expire' => 'normal']);
    }

    /** Désactive immédiatement un compte (sans le supprimer) */
    public function disableUser(string $name): void
    {
        $this->modifyUser($name, ['expire' => 'now']);
    }

    /**
     * Définit une date d'expiration automatique (format YYYY-MM-DD).
     * Le compte sera désactivé tout seul à cette date par DSM.
     */
    public function setUserExpiry(string $name, string $date): void
    {
        $this->modifyUser($name, ['expire' => $date]);
    }

    public function deleteUser(string $name): void
    {
        $r = $this->call('entry.cgi', [
            'api'     => 'SYNO.Core.User',
            'version' => '1',
            'method'  => 'delete',
            'name'    => json_encode([$name]),
        ]);

        if (!($r['success'] ?? false)) {
            throw new RuntimeException(
                'Suppression échouée (code DSM ' . ($r['error']['code'] ?? '?') . ')'
            );
        }
    }

    // ── Lister les utilisateurs ───────────────────────────────

    /**
     * Liste tous les utilisateurs DSM.
     * Essaie d'abord avec les infos de groupes (additional),
     * puis en mode minimal si ça échoue.
     */
    public function listUsers(): array
    {
        // Essai avec groupes + email + description
        $r = $this->call('entry.cgi', [
            'api'        => 'SYNO.Core.User',
            'version'    => '1',
            'method'     => 'list',
            'offset'     => '0',
            'limit'      => '500',
            'additional' => '["groups","email","description","expired"]',
        ]);

        if (($r['success'] ?? false) && !empty($r['data']['users'])) {
            return $r['data']['users'];
        }

        // Fallback : appel minimal sans additional
        $r = $this->call('entry.cgi', [
            'api'     => 'SYNO.Core.User',
            'version' => '1',
            'method'  => 'list',
            'offset'  => '0',
            'limit'   => '500',
        ]);

        if (!($r['success'] ?? false)) {
            throw new RuntimeException(
                'DSM list échoué (code ' . ($r['error']['code'] ?? '?') . ')'
            );
        }

        return $r['data']['users'] ?? [];
    }

    /** Infos détaillées d'un seul utilisateur (pour debug) */
    public function getUser(string $name): array
    {
        $r = $this->call('entry.cgi', [
            'api'        => 'SYNO.Core.User',
            'version'    => '1',
            'method'     => 'get',
            'name'       => $name,
            'additional' => '["groups","email","description"]',
        ]);
        return ($r['success'] ?? false) ? ($r['data'] ?? []) : [];
    }

    // ── Supervision système ───────────────────────────────────
    // Ces APIs varient selon les versions de DSM : chaque méthode
    // renvoie [] en cas d'échec pour que la page se dégrade proprement.

    private function tryCall(array $params): array
    {
        try {
            $r = $this->call('entry.cgi', $params);
            return ($r['success'] ?? false) ? ($r['data'] ?? []) : [];
        } catch (Exception) {
            return [];
        }
    }

    /** Infos système : modèle, version DSM, uptime, température */
    public function getSystemInfo(): array
    {
        return $this->tryCall([
            'api' => 'SYNO.Core.System', 'version' => '1', 'method' => 'info',
        ]);
    }

    /** Charge CPU + mémoire en temps réel */
    public function getUtilization(): array
    {
        return $this->tryCall([
            'api' => 'SYNO.Core.System.Utilization', 'version' => '1', 'method' => 'get',
        ]);
    }

    /** Volumes et disques (espace utilisé / total, état, température) */
    public function getStorage(): array
    {
        $d = $this->tryCall([
            'api' => 'SYNO.Storage.CGI.Storage', 'version' => '1', 'method' => 'load_info',
        ]);
        if (!$d) {
            $d = $this->tryCall([
                'api' => 'SYNO.Core.Storage.Volume', 'version' => '1', 'method' => 'list',
            ]);
        }
        return $d;
    }

    /** Connexions en cours (qui est connecté) */
    public function getConnections(): array
    {
        $d = $this->tryCall([
            'api' => 'SYNO.Core.CurrentConnection', 'version' => '1', 'method' => 'list',
            'offset' => '0', 'limit' => '200',
        ]);
        return $d['items'] ?? $d['connections'] ?? $d['data'] ?? (is_array($d) ? $d : []);
    }

    /** Tâches Hyper Backup et leur dernier résultat */
    public function getBackupTasks(): array
    {
        foreach ([
            ['api' => 'SYNO.Backup.Task',       'version' => '1', 'method' => 'list'],
            ['api' => 'SYNO.SDS.Backup.Client.Common.Statistic', 'version' => '1', 'method' => 'get'],
        ] as $p) {
            $d = $this->tryCall($p);
            if (!empty($d['task_list'])) return $d['task_list'];
            if (!empty($d['tasks']))     return $d['tasks'];
        }
        return [];
    }

    /**
     * Quotas disque par utilisateur.
     * Retourne un map [username => ['used'=>octets, 'limit'=>octets|0, 'volume'=>...]].
     * Nécessite que les quotas utilisateur soient activés sur le volume DSM.
     */
    public function getQuotas(): array
    {
        $d = $this->tryCall([
            'api' => 'SYNO.Core.Quota', 'version' => '1', 'method' => 'list',
            'offset' => '0', 'limit' => '500',
        ]);
        $rows = $d['items'] ?? $d['quotas'] ?? (is_array($d) ? $d : []);

        $map = [];
        foreach ((array)$rows as $q) {
            if (!is_array($q)) continue;
            $name = $q['user'] ?? $q['name'] ?? '';
            if (!$name) continue;
            // DSM renvoie souvent les tailles en Mo
            $usedMb  = (float)($q['used_size']  ?? $q['used']  ?? 0);
            $limitMb = (float)($q['quota']      ?? $q['limit'] ?? 0);
            $map[$name] = [
                'used'   => $usedMb  * 1048576,
                'limit'  => $limitMb * 1048576,
                'volume' => $q['volume'] ?? $q['share'] ?? '',
            ];
        }
        return $map;
    }

    // ── Sécurité : blocage d'IP (AutoBlock) ───────────────────

    /** Liste des IP bloquées par DSM */
    public function getBlockedIps(): array
    {
        $d = $this->tryCall([
            'api' => 'SYNO.Core.Security.AutoBlock', 'version' => '1', 'method' => 'list',
            'offset' => '0', 'limit' => '500',
        ]);
        return $d['ips'] ?? $d['items'] ?? (is_array($d) ? $d : []);
    }

    /** Bloque une adresse IP. Tente plusieurs formats de paramètre. */
    public function blockIp(string $ip): bool
    {
        foreach ([
            ['ip'  => json_encode([['ip' => $ip]])],
            ['ip'  => $ip],
            ['ips' => json_encode([$ip])],
        ] as $extra) {
            $r = $this->call('entry.cgi', array_merge([
                'api' => 'SYNO.Core.Security.AutoBlock', 'version' => '1', 'method' => 'add',
            ], $extra));
            if ($r['success'] ?? false) return true;
        }
        return false;
    }

    /** Débloque une adresse IP. */
    public function unblockIp(string $ip): bool
    {
        foreach ([
            ['ip'  => json_encode([['ip' => $ip]])],
            ['ip'  => $ip],
            ['ips' => json_encode([$ip])],
        ] as $extra) {
            $r = $this->call('entry.cgi', array_merge([
                'api' => 'SYNO.Core.Security.AutoBlock', 'version' => '1', 'method' => 'remove',
            ], $extra));
            if ($r['success'] ?? false) return true;
        }
        return false;
    }

    // ── Groupes ───────────────────────────────────────────────

    public function listGroups(): array
    {
        $r = $this->call('entry.cgi', [
            'api'     => 'SYNO.Core.Group',
            'version' => '1',
            'method'  => 'list',
            'offset'  => '0',
            'limit'   => '200',
        ]);
        return $r['data']['groups'] ?? [];
    }

    public function addUserToGroup(string $group, string $user): void
    {
        $this->call('entry.cgi', [
            'api'     => 'SYNO.Core.Group.Member',
            'version' => '1',
            'method'  => 'add',
            'name'    => $group,
            'members' => json_encode([$user]),
        ]);
    }

    public function removeUserFromGroup(string $group, string $user): void
    {
        $this->call('entry.cgi', [
            'api'     => 'SYNO.Core.Group.Member',
            'version' => '1',
            'method'  => 'delete',
            'name'    => $group,
            'members' => json_encode([$user]),
        ]);
    }

    // ── HTTP ──────────────────────────────────────────────────

    private function call(string $cgi, array $params): array
    {
        if ($this->sid) $params['_sid'] = $this->sid;

        $ch = curl_init($this->base . '/' . $cgi);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($params),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,   // échoue vite si le port est injoignable
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_FOLLOWLOCATION => true, // suit une éventuelle redirection HTTP→HTTPS
        ]);

        $raw  = curl_exec($ch);
        $err  = curl_error($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($err)      throw new RuntimeException("cURL [$cgi]: $err");
        if ($code >= 500) throw new RuntimeException("DSM a renvoyé HTTP $code");

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new RuntimeException("Réponse DSM non-JSON : " . mb_substr($raw, 0, 200));
        }

        return $data;
    }
}
