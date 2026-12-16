# Kits trimestrais "Vivos em Jesus" (VEJ)

Todos os trimestres, os quatro kits da Escola Sabatina Infantil — **Primeiros Passos**, **Iniciantes**, **Jardim de Infância** e **Primários** — recebem um novo conjunto de artigos (Guia do Professor, Recursos, Músicas, Playbacks, Podcast, Versos Cantados, Powerpoints/Apresentações).

O comando `wp vej-kits clone` copia os artigos do trimestre anterior para os kits do novo trimestre, trocando o trimestre (e o ano do ciclo, quando muda) nos títulos, slugs e links do B2. Poupa a criação manual de ~22 artigos e ~270 linhas de downloads.

```
wp vej-kits clone --from=<ano+trimestre> --to=<ano+trimestre> [--skip=<grupos>] [--dry-run]
```

| Opção | Descrição |
|---|---|
| `--from` | Ano e trimestre de origem, por ex. `A4T` |
| `--to` | Ano e trimestre de destino, por ex. `B1T` |
| `--skip` | Grupos a ignorar, separados por vírgulas: `primeiros-passos`, `iniciantes`, `jardim-de-infancia`, `primarios` |
| `--dry-run` | Mostra o que seria criado, sem gravar nada |

O ano pode ser omitido nos dois (`--from=3T --to=4T`) enquanto só existir um ano com kits desses trimestres; se houver mais do que um, o comando para e pede o ano.

**Primeiros Passos** não tem ciclo de anos: os kits são encontrados só pelo trimestre e o ano nunca é trocado.

## O que o comando faz

Para cada um dos quatro kits:

1. Encontra o kit de origem e o kit de destino pelo título — por ex. `Iniciantes (Ano A - 4T)` → `Iniciantes (Ano B - 1T)`. Se o kit de destino já tiver artigos criados à mão (nenhum copiado por este comando), é ignorado com um aviso.
2. Copia cada artigo da lista do kit de origem para um **novo artigo em rascunho**:
   - **Título:** `3.ºT` → `4.ºT`, `3T` → `4T`; se o ano mudar, `Ano A` → `Ano B`. O slug é gerado de novo a partir do título.
   - **Taxonomias** (Departamentos, Sedes, Owner, Tipos de ficheiros), **imagem de destaque** e termo principal do Yoast: iguais aos do original.
   - **Downloads:** nome, formato e tamanho iguais; no link, a pasta `/3T/` passa a `/4T/` e `3T`, `3º` ou `3_T` no nome do ficheiro passam a `4T`, `4º`, `4_T`. Se o ano mudar, a pasta `/ano-a/` passa a `/ano-b/`, e `Ano A` ou `_A_4_T` no nome do ficheiro passam a `Ano B` e `_B_1_T`.
3. Acrescenta os novos artigos à lista do kit de destino, pela mesma ordem.
4. No fim, lista **todos os caminhos de ficheiros esperados no B2** (bucket `upasd-recursos`), para servir de lista de uploads.

O que o comando **não** faz:

- **Não altera os artigos nem os kits de origem.**
- **Não define a imagem de capa do kit** — a arte muda todos os trimestres, por isso fica a cargo do editor.
- **Não verifica nem envia ficheiros para o B2** — os uploads são manuais.
- **Não publica nada** — os artigos ficam em rascunho, e a página do kit só mostra artigos publicados.

Pode ser executado mais do que uma vez: artigos já copiados para o kit de destino (marcados com o meta `_vej_cloned_from`) são ignorados.

## Passo a passo (produção)

No servidor, O wp-cli corre no serviço `cli`:

```
docker compose --profile debug run --rm -T cli wp <comando>
```

### 1. Criar os kits vazios do novo trimestre

No WordPress, em **Kits → Adicionar novo**, criar os quatro kits com títulos que sigam exatamente o padrão:

- `Primeiros Passos (4T)`
- `Iniciantes (Ano A - 4T)`
- `Jardim de Infância (Ano A - 4T)`
- `Primários (Ano A - 4T)`

Os kits de Primeiros Passos repetem-se todos os anos: se o do trimestre já existir, não criar outro.

O título tem de **começar** pelo nome do grupo e **terminar** em `nT)`. Usar um slug com o trimestre (por ex. `iniciantes-ano-a-4t`), para não ocupar slugs genéricos como `/kits/iniciantes/`.

### 2. Fazer cópia de segurança da base de dados

```
F=~/backups/recursos-db-$(date +%Y%m%d)-pre-vej.sql.gz
docker compose exec -T db sh -c 'exec mysqldump -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" --single-transaction --quick --routines --triggers --events --no-tablespaces --default-character-set=utf8mb4 --databases "$MYSQL_DATABASE" 2>/dev/null' | gzip > "$F"
zcat "$F" | tail -1   # deve terminar em "-- Dump completed on ..."
```

### 3. Simulação

```
docker compose --profile debug run --rm -T cli wp vej-kits clone --from=A4T --to=B1T --dry-run
```

Confirmar que:

- cada grupo mostra `kit <origem> -> kit <destino>` (sem avisos `kit missing`);
- os títulos têm o ano e o trimestre certos;
- a lista de caminhos B2 não tem restos do ano ou do trimestre antigo.

### 4. Execução

```
docker compose --profile debug run --rm -T cli wp vej-kits clone --from=A4T --to=B1T
```

Guardar a lista de caminhos B2 que aparece no fim.

### 5. Trabalho manual depois do comando

1. **Enviar os ficheiros para o B2** com os caminhos da lista. Se um ficheiro tiver outro nome, corrigir o link na linha correspondente do artigo.
2. **Rever as linhas de Músicas, Playbacks e Versos Cantados.** Os nomes vêm do trimestre anterior (as músicas e os versos mudam), por isso é preciso atualizar nomes, links e tamanhos. Os Powerpoints/Apresentações (`Lição 1–13`), os Podcasts e o Guia do Professor costumam manter os nomes, mas alguns incluem o trimestre (por ex. `Iniciantes Professor 4T`) e o comando não os altera.
3. **Atualizar os tamanhos** (MB) dos ficheiros que mudaram.
4. **Publicar cada artigo** quando os ficheiros estiverem no B2. O artigo aparece logo na página do kit.
5. **Definir a imagem de capa** de cada kit.

## Resolução de problemas

| Sintoma | Causa / solução |
|---|---|
| `kit missing (source -, target …)` | Não há kit de origem com esse título. Verificar o título do kit do trimestre anterior. |
| `kit missing (source …, target -)` | O kit de destino ainda não existe ou o título não segue o padrão (passo 1). |
| `title of N has no 3T marker` | O título do artigo de origem não tem o trimestre; o artigo é copiado com o mesmo título. Corrigir o título à mão. |
| `title of N has no "Ano A" marker` | O título do artigo de origem não tem o ano. Corrigir o título à mão. |
| `several kits match …` | Há kits de anos diferentes com o mesmo trimestre. Indicar o ano, por ex. `--from=A4T --to=B1T`. |
| `kit N was already filled by hand` | O kit de destino já tem artigos que não foram copiados por este comando; nada é acrescentado. Normal em Primeiros Passos. |
| `= … (already cloned as N)` | Esse artigo já foi copiado numa execução anterior; é ignorado. |
| Artigo em rascunho não aparece no kit | Comportamento esperado — só artigos publicados aparecem. |

## Reverter

- Apagar os rascunhos criados (**Artigos → Rascunhos**) e limpar a lista do kit de destino; ou
- Repor a cópia de segurança:

  ```
  zcat ~/backups/<ficheiro>.sql.gz | docker compose exec -T db sh -c 'mysql -u"$MYSQL_USER" -p"$MYSQL_PASSWORD"'
  ```

## Código

- Comando: `classes/cli/PA_CLI_VejKits.php` (carregado em `functions.php` só quando o wp-cli está ativo).
- Página do kit: `single-kit.blade.php` — só lista artigos publicados.
