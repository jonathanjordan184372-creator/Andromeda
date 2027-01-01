# Andromeda

![Andromeda: firewall PHP em camadas](docs/img/banner.svg)

## Firewall PHP — versão 4

Extensão da versão 3 (`src/Security/`). Para uso **somente em sistemas seus** ou com autorização escrita do dono.

## O que a versão 4 acrescenta

- **Mapa de origem** (`MapRenderer`): país, cidade e pontos em um mapa-múndi SVG, sem serviço externo de mapas.
- **Tipo de origem** (`GeoResolver`): marca IPs de saída do Tor e de faixas de datacenter.
- **Iscas** (`Decoy`): painel de admin falso (`/wp-admin`, `/phpmyadmin`, `/admin`) e arquivos-isca (`/.env`, `/backup.sql`, `/.git/config`) com um segredo fictício único por instalação.
- **Atraso limitado** (`Slots`): varredores ficam presos até 0,8 s, com no máximo N atrasos ao mesmo tempo, para não esgotar o PHP-FPM.

Explicação das peças e diagramas: [docs/ARQUITETURA.md](docs/ARQUITETURA.md).

### Como fica montado

![Árvore de arquivos e processos](docs/img/instalado.svg)

Painel de exemplo (dados fictícios):

![Painel de segurança](docs/img/dashboard-mockup.svg)

## Instalação

1. Copie `src/`, `bin/` e `.gitignore`. Crie `data/` e `var/`, com escrita só para o usuário do PHP.
2. **Geolocalização:** crie uma conta gratuita na MaxMind, baixe `GeoLite2-City.mmdb` para `data/` e rode `composer require geoip2/geoip2`.
3. **Canário:** `php -r 'echo bin2hex(random_bytes(12));' > data/canario.txt`
4. **Listas de origem:** agende `bin/update-intel.php` no cron (exemplo no próprio arquivo). Para faixas de datacenter, crie `data/datacenter-cidrs.txt` com as faixas publicadas pelos provedores de nuvem, uma por linha.

## Mudanças obrigatórias em versões anteriores

**1. Isolamento.** A contagem que dispara `isolate-server.sh` deve considerar só eventos com `isolar === true`. Sem isso, varreduras da internet podem derrubar o site.

**2. Front controller.** Chame o `Decoy` depois da normalização do caminho (o caminho precisa estar decodificado antes de qualquer regra) e antes do roteamento:

```php
// public/index.php (trecho)
$geo = new \Security\GeoResolver(
    mmdbPath: __DIR__ . '/../data/GeoLite2-City.mmdb',
    torExits: file(__DIR__ . '/../data/tor-exits.txt', FILE_IGNORE_NEW_LINES) ?: [],
    datacenterCidrs: file(__DIR__ . '/../data/datacenter-cidrs.txt', FILE_IGNORE_NEW_LINES) ?: [],
);

$decoy = new \Security\Decoy(
    canario: trim((string) file_get_contents(__DIR__ . '/../data/canario.txt')),
    slots: new \Security\Slots(__DIR__ . '/../var/slots', max: 20),
    registrar: fn (string $tipo, array $dados) => $logger->registrar($tipo, $dados + $geo->lookup($dados['ip'])), // seu logger da v2
);

if ($decoy->interceptar($_SERVER['REQUEST_METHOD'], $caminho, $ip, $_SERVER['HTTP_USER_AGENT'] ?? '', $_POST)) {
    exit;
}
```

**3. Dashboard.** Use os eventos das últimas 24 h (a mesma fonte dos KPIs da versão 3), com `lat`, `lon` e `severidade`:

```php
echo \Security\MapRenderer::svg(\Security\MapRenderer::agregar($eventosDas24h));
```

## Privacidade (LGPD)

- IP e localização são dado pessoal. Defina uma retenção de logs (sugestão: 30 dias) e restrinja o dashboard aos IPs administrativos.
- Iscas nunca gravam a senha digitada: só o tamanho e se ela é o canário.
- Não publique `data/`, `var/`, logs nem `.mmdb`. O `.gitignore` já cobre isso.

## Limites

- A geolocalização por IP é aproximada, sobretudo na cidade. VPN, Tor e botnets mostram o IP do intermediário, não o do atacante.
- O mapa não desenha continentes (não há arquivo de contornos). Para ter contornos, adicione um GeoJSON simplificado.
- Iscas atraem e registram varreduras. Elas não bloqueiam um ataque específico com garantia.
- Nada disto substitui atualização de software, WAF, backups testados, SSH só com chave e 2FA no painel de hospedagem.
- Rode a suíte de testes antes de colocar em produção: `php tests/run.php` (sem dependências, só PHP 8.1+). Ela cobre as iscas, o limite de atrasos, a origem de IP e o mapa — mas não substitui testar no seu servidor, com o seu PHP e a sua configuração.
