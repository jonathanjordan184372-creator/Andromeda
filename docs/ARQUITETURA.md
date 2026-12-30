# Arquitetura do firewall (versão 4)

Este documento explica cada peça do firewall, a ordem em que elas rodam e o motivo de cada escolha. Os diagramas estão em `docs/diagrams/` e aparecem direto nesta página.

## 1. Visão geral

![Visão geral](diagrams/01-visao-geral.svg)

| Peça | Arquivo | Função |
|---|---|---|
| Nginx | `nginx.conf` | limite de corpo, arquivos ocultos e timeouts contra slowloris |
| Front controller | `public/index.php` | ponto de entrada; chama o firewall antes da aplicação |
| Firewall | `src/Security/Firewall.php` | orquestra as camadas e registra os eventos |
| Rede | `src/Security/Network.php` | comparação CIDR de IPv4 e IPv6 |
| Payload | `src/Security/PayloadInspector.php` | regras de SQLi, XSS, LFI e comando, com decodificação em camadas |
| Estado | `src/Security/StateStore.php` | contadores e bans guardados em `var/` |
| Iscas | `src/Security/Decoy.php` | rotas e arquivos falsos |
| Atraso | `src/Security/Slots.php` | limite de atrasos simultâneos |
| Origem | `src/Security/GeoResolver.php` | país, cidade e tipo de origem |
| Mapa | `src/Security/MapRenderer.php` | agregação e desenho do mapa em SVG |
| Listas | `bin/update-intel.php` | atualiza a lista de saídas do Tor |
| Painel | `/_security` | KPIs, mapa e eventos recentes |

## 2. Ordem das camadas

![Fluxo de uma requisição](diagrams/02-fluxo-requisicao.svg)

A ordem importa:

- **Normalizar primeiro.** Se as regras vissem `%2e%2e/`, uma requisição codificada passaria por baixo de todas elas. Por isso o caminho é decodificado antes de qualquer comparação.
- **Listas antes do rate limit.** Um IP bloqueado não gasta contador nem processamento.
- **Iscas antes do payload.** Varreduras batem nas rotas falsas, e elas não precisam passar pela inspeção pesada.
- **Painel por último.** Rotas `/_security` respondem 404 para quem não é admin, então quem varre não descobre que o painel existe.

## 3. Iscas (Decoy)

![Fluxo das iscas](diagrams/06-iscas.svg)

- **Canário.** Um segredo fictício, gerado uma vez por instalação e guardado em `data/canario.txt`. Ele aparece no `.env` falso. Se alguém tentar entrar no login falso com esse valor, sabemos que leu a isca e tentou usar o segredo: a severidade sobe para `alta`.
- **Login falso.** Nunca autentica. Grava o nome de usuário, o tamanho da senha e se ela é o canário. A senha em si nunca é gravada.
- **Sem dado real.** O `.env` aponta para um IP privado fictício e para um host `.invalid`, domínio reservado para testes pela RFC 2606.
- **Atraso.** Até 0,8 s, para tornar a varredura mais lenta. Só acontece se houver vaga no `Slots`.

## 4. Atraso limitado (Slots)

Um `usleep` ocupa um worker do PHP-FPM. Sem limite, uma onda de varredura ocupa todos os workers e o site para, mesmo sem ataque real.

O `Slots` guarda um contador em `var/slots`:

1. `fopen('c+')` abre o arquivo sem apagá-lo.
2. `flock(LOCK_EX)` garante que só um processo mexe no contador por vez.
3. Se o valor já chegou ao limite (20 por padrão), a requisição não atrasa.
4. Senão, incrementa, dorme e decrementa no `finally`, mesmo se o sono for interrompido.

Se a trava não for obtida, o atraso é pulado. Ele é uma comodidade, não uma barreira, então a falha cai no lado seguro: responder rápido.

## 5. Isolamento e contagem de incidentes

![Antes e depois da contagem](diagrams/03-isolamento.svg)

O PHP nunca isola o servidor sozinho. Ele só registra eventos. Quem isola é o script root `isolate-server.sh`, chamado com sudo, e só quando a quantidade de eventos marcados como críticos (`isolar = true`) passa do limite dentro da janela de tempo.

Os eventos de isca têm `isolar = false`. Assim, um varredor qualquer, mesmo fazendo centenas de acessos, não consegue derrubar o site. Essa separação é o que torna o isolamento seguro de acionar.

## 6. Origem: país, cidade e tipo (GeoResolver)

- **Geolocalização.** Vem da base GeoLite2-City, lida no próprio servidor pela biblioteca `geoip2/geoip2`. Nenhuma consulta sai para um serviço externo por requisição.
- **Tipo de origem.** Vem de duas listas locais:
  - `tor`: o IP está em `data/tor-exits.txt`. A lista é carregada num conjunto (`array_fill_keys`), então a consulta é direta.
  - `datacenter`: o IP cai em alguma faixa de `data/datacenter-cidrs.txt` (ver seção 7).
  - `outro`: nenhuma das anteriores.
- **Cache.** Cada IP é resolvido uma vez por requisição.
- **Sem informação.** IP privado ou não encontrado recebe país `??` e sem coordenadas. Esses eventos não aparecem no mapa.

## 7. Faixas CIDR

![Teste de faixa CIDR](diagrams/05-cidr.svg)

Uma faixa como `192.168.0.0/20` diz quais bits do IP têm de bater com a rede. O código faz isso em três passos:

1. Converte IP e rede para bytes com `inet_pton`: 4 bytes para IPv4, 16 para IPv6. Se os tamanhos diferem, a faixa é de outra família e é ignorada.
2. Compara os bytes inteiros do começo, com `intdiv(bits, 8)`.
3. No byte parcial, aplica uma máscara: `(0xFF << (8 - resto)) & 0xFF`.

Como trabalha com bytes, a mesma função serve para IPv6 sem mudança.

## 8. Mapa de origem

![Do IP ao ponto no mapa](diagrams/04-mapa.svg)

- **Projeção equirretangular.** A longitude vira x e a latitude vira y. Essa projeção distorce as áreas perto dos polos, mas é simples e não exige arquivo de geometria.
- **Agregação por grau.** Os pontos são arredondados para o grau inteiro (cerca de 111 km). O mapa mostra regiões, não a casa de alguém. Isso também impede que o dashboard vire um rastreador de pessoas.
- **Raio pelo log da contagem.** Um IP muito ativo não esconde os outros, porque o raio cresce devagar.

Limite: o mapa não desenha continentes. Para incluí-los, adicione um GeoJSON simplificado e um `<path>` por país.

## 9. Atualização das listas

`bin/update-intel.php` roda por cron:

- baixa a lista de saídas do Tor;
- rejeita respostas com menos de 100 IPs válidos, para que uma resposta truncada não apague a lista boa;
- escreve num arquivo temporário e troca pelo definitivo com `rename()`, que é atômico no mesmo sistema de arquivos.

O cron roda com `-d allow_url_fopen=1`. Só o CLI precisa disso; o `php.ini` do site continua com a opção desligada.

## 10. Dados pessoais

- IP e localização são dado pessoal (LGPD). Defina a retenção dos logs (sugestão: 30 dias) e apague o que passar disso.
- As iscas não guardam a senha digitada.
- O dashboard deve ficar restrito aos IPs administrativos.

## 11. Limites

- A localização por IP é aproximada, sobretudo na cidade. VPN, Tor e botnets escondem a origem real.
- As iscas registram e atrasam varreduras, mas não bloqueiam um ataque específico com garantia.
- O código desta versão não foi executado num servidor. Antes de produção, rode a suíte de testes.
