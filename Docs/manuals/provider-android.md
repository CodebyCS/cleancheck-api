# Instalação, atualização e manual do prestador (Android)

Guia para instalar uma build Android de teste, verificar o ambiente e executar o percurso do prestador. Os passos abaixo descrevem o contrato atualmente documentado pela API; não afirmam que uma build ou aparelho específico já foi validado.

## Antes de instalar

- Obter da equipa o APK Android aprovado e o ambiente de API que a build deve usar.
- Ter uma conta fictícia ativa com perfil `service_provider` e tarefas atualmente atribuídas.
- Registar a versão, o commit e o ID da build indicados no canal de distribuição.
- Confirmar que o aparelho consegue aceder à URL configurada na build. `localhost` no Android aponta para o próprio aparelho; para uma API local, usar o endereço de rede apropriado ao emulador ou ao aparelho físico.

Não colocar passwords, tokens ou dados pessoais no relatório de teste.

## Instalar a app Android

1. Descarregar o APK através do canal indicado pela equipa. Confirmar com a equipa que corresponde à versão e ao ambiente pretendidos.
2. Abrir o APK no Android e seguir os passos do instalador. Se o Android pedir autorização para instalar a partir dessa origem, autorizá-la apenas para o canal usado pela equipa.
3. Abrir CleanCheck pelo ícone da app. Esta é uma build instalável: o percurso de teste não deve exigir Expo Go, Metro ou uma sessão de desenvolvimento do autor.
4. No ecrã de diagnóstico da app, testar a ligação à API. Como referência independente, `GET /api/health` deve devolver HTTP `200` e `status: ok`.
5. Se o diagnóstico falhar, confirmar a URL e se o servidor está acessível a partir do aparelho antes de testar login ou tarefas.

## Atualizar a app

1. Obter o novo APK aprovado e registar o seu ID, versão e commit.
2. Instalar a nova versão sobre a existente. Não desinstalar primeiro: isso pode apagar dados locais da app.
3. Se o Android recusar a instalação por incompatibilidade de assinatura ou versão, parar e pedir à equipa uma build compatível. Não contornar o aviso apagando a app instalada.
4. Depois da atualização, abrir a app, confirmar o ambiente no diagnóstico e iniciar sessão novamente se necessário.

Os passos para instalar a **API** a partir de um checkout local constam em [acceptance/phase-1-v0.1.md](../acceptance/phase-1-v0.1.md). Para atualizar ou recuperar a API de demonstração alojada, seguir [deployment/plesk.md](../deployment/plesk.md). Estes procedimentos são distintos da instalação do APK.

## Percurso do prestador

### 1. Iniciar sessão e abrir uma tarefa

1. Entrar com a conta fictícia de prestador fornecida pela equipa. O endpoint mobile é `POST /api/mobile/login`; os pedidos protegidos usam `Authorization: Bearer <access_token>`. Ver [contrato de autenticação](../contracts/authentication.md).
2. Consultar a lista **Hoje/Próximas** e abrir uma tarefa. A API usa `GET /api/my/tasks` e `GET /api/my/tasks/{id}`. Só devolve tarefas atualmente atribuídas a esse prestador; após reatribuição, o prestador anterior recebe `404`.
3. Confirmar imóvel, morada, horário e estado no detalhe da tarefa. Para iniciar, usar `POST /api/my/tasks/{id}/start`; a tarefa tem de estar pendente e a hora agendada já tem de ter chegado.

### 2. Preencher a checklist

1. Consultar `GET /api/my/tasks/{id}/checklist`. A resposta fornece os itens e indica se cada um é obrigatório; não inventar nem substituir itens.
2. Com a tarefa em curso, marcar um item através de `PATCH /api/my/tasks/{id}/checklist/items/{itemId}` com `{ "done": true }`. Para desmarcar, enviar `false`.
3. A API conserva a data e o utilizador que marcou cada item. A checklist incompleta não bloqueia a conclusão da tarefa.

Ver [contrato das checklists](../contracts/checklists.md).

### 3. Enviar fotografia ou vídeo

Para prova de produção, usar `POST /api/my/tasks/{id}/evidence` com `multipart/form-data` no campo `file`. A API aceita JPG, PNG, WEBP, HEIC ou HEIF até 10 MB para fotografia; MP4 ou MOV até 50 MB para vídeo. O envio é permitido quando a tarefa está `in_progress`, `completed` ou `rejected`. Uma resposta `201` confirma que o ficheiro e os metadados foram guardados. O envio é opcional e não substitui a execução. O contrato de produção não define limite de duração para vídeo.

Não confundir com `POST /api/my/tasks/{id}/evidence-trials`: essa rota cria um registo experimental, devolve `is_trial: true`, não altera a tarefa e elimina o ficheiro após 30 dias. Usá-la apenas quando a equipa indicar que a build está em modo de ensaio. Ver [contrato do ensaio](../contracts/evidence-trial.md) e [contrato das tarefas](../contracts/tasks.md).

### 4. Guardar a execução

Enviar respostas e observações para `POST /api/my/tasks/{id}/executions`. O cliente não envia autor, tarefa nem estado do envio: a API obtém a autoria da sessão e associa a execução à tarefa.

```json
{
  "idempotency_key": "UUID-NOVO-PARA-ESTA-SUBMISSAO",
  "responses": [{ "key": "item_confirmado", "value": true }],
  "observations": "Observação fictícia para validação.",
  "evidence_ids": [42]
}
```

Usar as respostas e chaves dos itens efetivamente fornecidos pela checklist/equipa; o exemplo é ilustrativo. A repetição da mesma execução com a mesma chave e o mesmo conteúdo devolve o registo existente. A mesma chave com conteúdo diferente devolve `409`. Ver [contrato de execuções](../contracts/task-executions.md).

### 5. Corrigir uma execução rejeitada

Admin ou Supervisor registam a rejeição e o motivo. O prestador atualmente atribuído consulta o motivo e envia a correção como uma nova execução na mesma tarefa, com um novo `idempotency_key` e `correction_of_execution_id` a apontar para a execução rejeitada. A API conserva respostas, provas e autoria anteriores; a correção não cria outra tarefa.

O exemplo completo e as permissões estão no [contrato de execuções](../contracts/task-executions.md). A disponibilidade do endpoint na API não confirma que a build mobile tenha interface para este percurso.

## Sessão e falhas de rede

- Uma resposta HTTP `401` significa que a sessão está ausente/expirada ou que a conta está inativa. A falha de rede não é um `401` e não prova que a sessão expirou.
- Se a rede cair durante o upload de evidência e não chegar resposta, o resultado pode ser desconhecido: a API pode ter guardado o ficheiro. O endpoint binário não tem chave de idempotência; uma repetição cega pode criar duplicado. Não apresentar sucesso nem repetir automaticamente. Registar a tarefa e a hora aproximada e pedir à equipa que confirme o estado antes de novo envio.
- A regra de repetição segura da execução só vale para a mesma chave e o mesmo conteúdo; não se estende ao upload do ficheiro.

## Registo de cada teste

Registar aparelho e tipo (real/emulador), modelo, versão Android/API, versão/ID/commit da build, ambiente, responsável, data, cenário, resultado e erro observado. Não incluir credenciais ou tokens. Assinalar como **bloqueado** qualquer percurso que dependa de conta, tarefa, permissão ou interface não disponível. Um teste num emulador não conta como teste num aparelho real.

Este guia não constitui evidência de instalação, atualização ou validação. Registar apenas os passos realmente executados e os resultados observados.
